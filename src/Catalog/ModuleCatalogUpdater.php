<?php

namespace App\Catalog;

use App\Dolibarr\DescriptorData;
use App\Entity\Coverage;
use App\Entity\Feature;
use App\Entity\FeatureLink;
use App\Entity\Module;
use App\Entity\ModuleDependency;
use App\Entity\ModuleRelease;
use App\Entity\ModuleSource;
use App\Enum\CoverageDegree;
use App\Enum\CoverageOrigin;
use App\Enum\DependencyType;
use App\Enum\FeatureLinkType;
use App\Enum\SourceType;
use App\Repository\FeatureRepository;
use App\Repository\ModuleRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Upserts collected data into the catalogue. Idempotent: replaying the same
 * collection changes nothing. Collected fields are overwritten; human
 * assertions (validated coverages) are left untouched.
 */
final class ModuleCatalogUpdater
{
    /** @var array<string, Module> modules created during this unit of work */
    private array $pendingModules = [];

    /** @var array<string, Feature> features created during this unit of work */
    private array $pendingFeatures = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ModuleRepository $modules,
        private readonly FeatureRepository $features,
    ) {
    }

    /**
     * @return array{module: Module, created: bool}
     */
    public function upsertDescriptor(DescriptorData $data, SourceType $sourceType, string $reference, bool $core = false): array
    {
        $key = Module::keyFromClassName($data->className);
        $module = $this->pendingModules[$key] ?? $this->modules->findOneByKey($key);
        $created = null === $module;
        if ($created) {
            $module = new Module($key, $data->className, $data->name);
            $this->em->persist($module);
            $this->pendingModules[$key] = $module;
        }

        $module->setClassName($data->className)
            ->setName($data->name)
            ->setNumero($data->numero)
            ->setFamily($data->family)
            ->setDescription($data->description)
            ->setEditorName($data->editorName)
            ->setEditorUrl($data->editorUrl)
            ->setModuleParts($data->moduleParts)
            ->setRightsCount($data->rightsCount)
            ->setCore($core)
            ->touch();

        if (null !== $data->version) {
            $release = $module->findRelease($data->version);
            if (null === $release) {
                $release = new ModuleRelease($module, $data->version);
                $module->addRelease($release);
            }
            $release->setDolibarrMin($data->dolibarrMin)->setPhpMin($data->phpMin)->touch();
        }

        $this->replaceDependencies($module, $data);

        $source = null;
        foreach ($module->getSources() as $existing) {
            if ($existing->getType() === $sourceType && $existing->getReference() === $reference) {
                $source = $existing;
                break;
            }
        }
        if (null === $source) {
            $source = new ModuleSource($module, $sourceType, $reference);
            $module->addSource($source);
        }
        $source->record($data->toArray());

        return ['module' => $module, 'created' => $created];
    }

    /**
     * Imports a parsed docs/features.yml as coverages of $module.
     * Features without catalog_ref become module-local features.
     *
     * @return int number of features imported
     */
    public function importManifest(Module $module, array $manifest, string $evidence): int
    {
        $featuresById = [];
        foreach ($manifest['features'] as $item) {
            $ref = $item['catalog_ref'] ?? $item['id'];
            $feature = $this->findOrCreateFeature($ref, $item['label_fr']);
            if (null === $item['catalog_ref']) {
                // module-local feature: the manifest is authoritative for its texts
                $feature->setSourceModule($module)
                    ->setLabelFr($item['label_fr'])
                    ->setLabelEn($item['label_en'])
                    ->setDescription($item['summary']);
            }
            $featuresById[$item['id']] = $feature;

            $coverage = $this->findCoverage($module, $feature);
            if (null === $coverage) {
                $coverage = new Coverage($module, $feature, CoverageDegree::fromManifestStatus($item['status']), CoverageOrigin::Auto);
                $module->addCoverage($coverage);
                $this->em->persist($coverage);
            } elseif (!$coverage->isCollectorOwned()) {
                continue;
            }
            $coverage->setDegree(CoverageDegree::fromManifestStatus($item['status']))
                ->setOrigin(CoverageOrigin::Auto)
                ->setConfidence(1.0)
                ->setEvidence($evidence)
                ->setSince($item['since']);
        }

        // feature dependencies declared in the manifest (ids of the same manifest, or catalogue refs)
        foreach ($manifest['features'] as $item) {
            $source = $featuresById[$item['id']];
            foreach ($item['deps'] as $dep) {
                $target = $featuresById[$dep] ?? $this->pendingFeatures[$dep] ?? $this->features->findOneByRef($dep);
                if (null !== $target && $target !== $source) {
                    $source->addLink(new FeatureLink($source, $target, FeatureLinkType::DependsOn));
                }
            }
        }

        return count($featuresById);
    }

    public function flush(): void
    {
        $this->em->flush();
        $this->pendingModules = [];
        $this->pendingFeatures = [];
    }

    private function replaceDependencies(Module $module, DescriptorData $data): void
    {
        $wanted = [];
        foreach ([
            [DependencyType::Depends, $data->depends],
            [DependencyType::RequiredBy, $data->requiredBy],
            [DependencyType::ConflictWith, $data->conflictWith],
        ] as [$type, $classes]) {
            foreach ($classes as $class) {
                $wanted[$type->value.':'.Module::keyFromClassName($class)] = [$type, $class];
            }
        }

        foreach ($module->getDependencies()->toArray() as $existing) {
            $id = $existing->getType()->value.':'.$existing->getTargetKey();
            if (isset($wanted[$id])) {
                unset($wanted[$id]);
            } else {
                $module->getDependencies()->removeElement($existing);
            }
        }
        foreach ($wanted as [$type, $class]) {
            $module->addDependency(new ModuleDependency($module, $type, $class));
        }
    }

    private function findOrCreateFeature(string $ref, string $label): Feature
    {
        $feature = $this->pendingFeatures[$ref] ?? $this->features->findOneByRef($ref);
        if (null === $feature) {
            $feature = new Feature($ref, $label);
            $this->em->persist($feature);
            $this->pendingFeatures[$ref] = $feature;
        }

        return $feature;
    }

    private function findCoverage(Module $module, Feature $feature): ?Coverage
    {
        foreach ($module->getCoverages() as $coverage) {
            if ($coverage->getFeature() === $feature) {
                return $coverage;
            }
        }

        return null;
    }
}
