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
        private readonly ?LocalFeatureMerger $merger = null,
    ) {
    }

    /** @var list<Module> modules that received the features of another (RM4005) */
    private array $mergedInto = [];

    /**
     * A module of Dolibarr's core is only described by a core descriptor: a
     * same-named descriptor found elsewhere (a fork, a patched copy) is ignored.
     *
     * @param array<string, mixed> $extraPayload kept with the source (repository metadata…)
     *
     * @return array{module: Module, created: bool, skipped: bool}
     */
    public function upsertDescriptor(DescriptorData $data, SourceType $sourceType, string $reference, bool $core = false, array $extraPayload = []): array
    {
        $key = Module::keyFromClassName($data->className);
        $module = $this->pendingModules[$key] ?? $this->modules->findOneByKey($key);
        if (null !== $module && $module->isCore() && !$core) {
            return ['module' => $module, 'created' => false, 'skipped' => true];
        }
        $created = null === $module;
        $fork = !empty($extraPayload['fork']);
        if ($created) {
            $module = new Module($key, $data->className, $data->name);
            $this->em->persist($module);
            $this->pendingModules[$key] = $module;
            $module->setForkOnly($fork);
        } elseif ($fork) {
            // a fork of a known module: one more source, the module itself (publisher, version,
            // description…) stays as its original describes it
            $this->recordSource($module, $sourceType, $reference, $data->toArray() + $extraPayload);

            return ['module' => $module, 'created' => false, 'skipped' => false];
        } elseif ($module->isForkOnly()) {
            $module->setForkOnly(false); // the original repository is now read: it describes the module
        }

        // A module found in several places (GitHub, Framagit, a zip…): every source keeps what it
        // says (its payload, shown on the module page) and the module merges them — the most recent
        // descriptor (highest version) is authoritative, an older one only fills what is missing,
        // and an empty value never erases a known one.
        $latest = $created ? null : $module->getLatestRelease()?->getVersion();
        $authoritative = $created || null === $latest || (null !== $data->version && version_compare($data->version, $latest, '>='));
        $pick = static fn (mixed $known, mixed $found) => $authoritative ? ($found ?? $known) : ($known ?? $found);
        $module->setClassName($authoritative ? $data->className : $module->getClassName())
            ->setName($authoritative ? $data->name : $module->getName())
            ->setNumero($pick($module->getNumero(), $data->numero))
            ->setFamily($pick($module->getFamily(), $data->family))
            ->setDescription($pick($module->getDescription(), $data->description))
            ->setEditorName($pick($module->getEditorName(), $data->editorName))
            ->setEditorUrl($pick($module->getEditorUrl(), $data->editorUrl))
            ->setCore($core)
            ->touch();
        if ($authoritative) {
            $module->setModuleParts($data->moduleParts)->setRightsCount($data->rightsCount);
        }

        if (null !== $data->version) {
            $release = $module->findRelease($data->version);
            if (null === $release) {
                $release = new ModuleRelease($module, $data->version);
                $module->addRelease($release);
            }
            $release->setDolibarrMin($data->dolibarrMin)->setPhpMin($data->phpMin)->touch();
        }

        if ($authoritative) {
            $this->replaceDependencies($module, $data);
        }

        $this->recordSource($module, $sourceType, $reference, $data->toArray() + $extraPayload);

        return ['module' => $module, 'created' => $created, 'skipped' => false];
    }

    private function recordSource(Module $module, SourceType $sourceType, string $reference, array $payload): void
    {
        foreach ($module->getSources() as $existing) {
            if ($existing->getType() === $sourceType && $existing->getReference() === $reference) {
                $existing->record($payload);

                return;
            }
        }
        $source = new ModuleSource($module, $sourceType, $reference);
        $module->addSource($source);
        $source->record($payload);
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
                    ->setOrigin(Feature::ORIGIN_MANIFEST)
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

    /**
     * Upserts a Dolistore product. It is attached to an already catalogued module
     * when exactly one module (not yet linked to another store product) has the
     * same normalized name or key; otherwise it becomes a store-only module
     * keyed "<prefix>-<id>" (e.g. dolistore-123, dolibiz-57888).
     *
     * @param array<string, mixed> $product  output of DolistoreParser::parseProduct()
     * @param string[]             $categories store categories the product is listed in, most specific first
     *
     * @return array{module: Module, created: bool, matched: bool}
     */
    public function upsertStoreProduct(array $product, array $categories, string $url, SourceType $sourceType = SourceType::Dolistore, string $keyPrefix = 'dolistore', bool $partial = false): array
    {
        $key = $keyPrefix.'-'.$product['id'];
        $module = null;
        foreach ($this->modules->findBySourceReference($sourceType, $url) as $candidate) {
            $module = $candidate;
        }
        if ($partial) {
            // a partial reading (API of the Dolistore, RM3983): what it does not give is what the source already holds
            $known = $module?->findSource($sourceType, $url)?->getPayload() ?? [];
            $product += $known + ['name' => (string) $product['id'], 'summary' => null, 'description' => null, 'priceEur' => null, 'author' => null, 'version' => null, 'releasedAt' => null, 'dolibarrMin' => null, 'dolibarrMax' => null, 'phpMin' => null];
            $categories = [] !== $categories ? $categories : ($known['categories'] ?? []);
            unset($product['categories']);
        }
        $matched = false;
        if (null === $module) {
            $module = $this->pendingModules[$key] ?? $this->modules->findOneByKey($key);
        }
        if (null === $module) {
            $module = $this->matchByName($product['name'], $sourceType);
            $matched = null !== $module;
        }
        $created = null === $module;
        if ($created) {
            $module = new Module($key, '', $product['name']);
            $this->em->persist($module);
            $this->pendingModules[$key] = $module;
        }
        $storeOnly = $module->isStoreOnly();

        if ($storeOnly) {
            $module->setName($product['name'])
                ->setDescription($product['summary'])
                ->setEditorName($product['author'])
                ->setUrl($url);
        } else {
            $module->setDescription($module->getDescription() && !$this->looksLikeLangKey($module->getDescription()) ? $module->getDescription() : $product['summary']);
            $module->setEditorName($module->getEditorName() ?? $product['author']);
            $module->setUrl($module->getUrl() ?? $url);
        }
        $module->setCategory($categories[0] ?? $module->getCategory())
            ->setPriceEur($product['priceEur'])
            ->touch();

        if (null !== $product['version']) {
            $release = $module->findRelease($product['version']) ?? new ModuleRelease($module, $product['version']);
            $module->addRelease($release);
            $release->setDolibarrMin($product['dolibarrMin'] ?? $release->getDolibarrMin())
                ->setDolibarrMax($product['dolibarrMax'])
                ->setPhpMin($product['phpMin'] ?? $release->getPhpMin())
                ->setReleasedAt(null !== $product['releasedAt'] ? new \DateTimeImmutable($product['releasedAt']) : $release->getReleasedAt())
                ->touch();
        }

        $source = $module->findSource($sourceType, $url);
        if (null === $source) {
            $source = new ModuleSource($module, $sourceType, $url);
            $module->addSource($source);
        }
        $source->record($product + ['categories' => $categories]);

        return ['module' => $module, 'created' => $created, 'matched' => $matched];
    }

    /**
     * Merges a store-only module into the module described by a descriptor:
     * sources, releases and coverages move over, store data fills the gaps,
     * then the store-only record is removed.
     */
    public function mergeInto(Module $from, Module $into): void
    {
        foreach ($from->getSources() as $source) {
            if (null === $into->findSource($source->getType(), $source->getReference())) {
                $copy = new ModuleSource($into, $source->getType(), $source->getReference());
                $copy->record($source->getPayload());
                $into->addSource($copy);
            }
        }
        foreach ($from->getReleases() as $release) {
            $target = $into->findRelease($release->getVersion());
            if (null === $target) {
                $target = new ModuleRelease($into, $release->getVersion());
                $into->addRelease($target);
            }
            $target->setDolibarrMin($target->getDolibarrMin() ?? $release->getDolibarrMin())
                ->setDolibarrMax($target->getDolibarrMax() ?? $release->getDolibarrMax())
                ->setPhpMin($target->getPhpMin() ?? $release->getPhpMin())
                ->setReleasedAt($target->getReleasedAt() ?? $release->getReleasedAt());
        }
        foreach ($from->getCoverages() as $coverage) {
            if (null === $this->findCoverage($into, $coverage->getFeature())) {
                $copy = new Coverage($into, $coverage->getFeature(), $coverage->getDegree(), $coverage->getOrigin());
                $copy->setConfidence($coverage->getConfidence())->setEvidence($coverage->getEvidence())
                    ->setSince($coverage->getSince())->setValidated($coverage->isValidated());
                $into->addCoverage($copy);
                $this->em->persist($copy);
            }
        }
        $into->setCategory($into->getCategory() ?? $from->getCategory())
            ->setPriceEur($into->getPriceEur() ?? $from->getPriceEur())
            ->setEditorName($into->getEditorName() ?? $from->getEditorName())
            ->setUrl($into->getUrl() ?? $from->getUrl());
        if (null === $into->getDescription() || $this->looksLikeLangKey((string) $into->getDescription())) {
            $into->setDescription($from->getDescription() ?? $into->getDescription());
        }
        foreach ($this->features->findBy(['sourceModule' => $from]) as $feature) {
            $feature->setSourceModule($into);
        }
        $this->mergedInto[] = $into;
        $this->em->remove($from);
    }

    public static function normalizeName(string $name): string
    {
        $name = mb_strtolower(trim((string) preg_replace('/\b(module|dolibarr|for|pour|v?\d+(\.\d+)*)\b/iu', ' ', $name)));

        return (string) preg_replace('/[^a-z0-9]+/', '', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) ?: $name);
    }

    private function matchByName(string $name, SourceType $sourceType = SourceType::Dolistore): ?Module
    {
        $normalized = self::normalizeName($name);
        if (strlen($normalized) < 4) {
            return null;
        }
        $candidates = array_filter(
            $this->modules->findStoreMatchCandidates($sourceType),
            fn (Module $m) => !$m->isCore() && (self::normalizeName($m->getName()) === $normalized || $m->getModuleKey() === $normalized),
        );

        return 1 === count($candidates) ? reset($candidates) : null;
    }

    private function looksLikeLangKey(string $text): bool
    {
        return !str_contains(trim($text), ' ');
    }

    public function flush(): void
    {
        $this->em->flush();
        $this->pendingModules = [];
        $this->pendingFeatures = [];
        // the listings of one module read by the agent each gave the same features: one formulation each
        foreach ($this->mergedInto as $module) {
            if (null !== $module->getId()) {
                $this->merger?->mergeDuplicates($module->getId());
            }
        }
        $this->mergedInto = [];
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
