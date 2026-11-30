<?php

namespace App\Command;

use App\Docs\DocsApplier;
use App\Docs\DocsFetcher;
use App\Docs\RawStore;
use App\Dolibarr\HookFeatureMap;
use App\Dolibarr\HookTriggerParser;
use App\Entity\Coverage;
use App\Entity\Feature;
use App\Entity\Module;
use App\Enum\CoverageDegree;
use App\Enum\CoverageOrigin;
use App\Twig\DocsExtension;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Features deduced from the code (RM3985): the hooks and triggers a module implements, read in the
 * files its repository keeps in the raw store (app:collect:docs), become features of their own
 * ("Commande client : validation (trigger)", "Hook doActions : …") linked to the module with the
 * origin of the link (hook or trigger) and the file as evidence. Runs again without changing what
 * did not change; the links a human validated are kept.
 */
#[AsCommand(name: 'app:features:hooks', description: 'Fonctionnalités déduites des hooks et triggers implémentés par les modules (lus dans leur dépôt).')]
final class FeaturesHooksCommand extends Command
{
    /** @var array<string, Feature> */
    private array $features = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RawStore $store,
        private readonly HookFeatureMap $map,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('module', null, InputOption::VALUE_REQUIRED, 'Un seul module (clé)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        foreach ($this->em->getRepository(Feature::class)->findBy(['origin' => Feature::ORIGIN_TECHNICAL]) as $f) {
            $this->features[$f->getRef()] = $f;
        }
        $qb = $this->em->getRepository(Module::class)->createQueryBuilder('m')->where('m.core = false')->andWhere('m.forkOnly = false')->orderBy('m.id');
        if (null !== $input->getOption('module')) {
            $qb->andWhere('m.moduleKey = :k')->setParameter('k', $input->getOption('module'));
        }
        $ids = array_column($qb->select('m.id')->getQuery()->getScalarResult(), 'id');
        $io->progressStart(\count($ids));
        [$read, $withHooks, $withTriggers, $links] = [0, 0, 0, 0];
        foreach (array_chunk($ids, 100) as $chunk) {
            foreach ($this->em->getRepository(Module::class)->findBy(['id' => $chunk]) as $module) {
                $io->progressAdvance();
                $found = $this->read($module);
                if (null === $found) {
                    continue; // nothing of its repository in the raw store: left as it is
                }
                ++$read;
                $found['hooks'] && ++$withHooks;
                $found['triggers'] && ++$withTriggers;
                if ($found !== $module->getImplemented()) {
                    $module->setImplemented($found);
                }
                $links += $this->link($module, $found);
            }
            $this->em->flush();
            $this->em->clear();
            $this->features = [];
            foreach ($this->em->getRepository(Feature::class)->findBy(['origin' => Feature::ORIGIN_TECHNICAL]) as $f) {
                $this->features[$f->getRef()] = $f;
            }
        }
        $io->progressFinish();
        // the technical features no module implements any more
        $this->em->getConnection()->executeStatement('DELETE FROM feature f WHERE f.origin = ? AND NOT EXISTS (SELECT 1 FROM coverage c WHERE c.feature_id = f.id) AND NOT EXISTS (SELECT 1 FROM feature_link l WHERE l.source_id = f.id OR l.target_id = f.id)', [Feature::ORIGIN_TECHNICAL]);
        $this->features = array_filter($this->features, fn (Feature $f) => null === $f->getId() || $this->em->getConnection()->fetchOne('SELECT 1 FROM feature WHERE id = ?', [$f->getId()]));
        $io->table(['Modules lus', 'avec des hooks', 'avec des triggers', 'liens module ↔ fonctionnalité', 'fonctionnalités techniques'], [[$read, $withHooks, $withTriggers, $links, \count($this->features)]]);

        return Command::SUCCESS;
    }

    /** @return array{hooks: array<string, string>, triggers: array<string, string>}|null method or code => file */
    private function read(Module $module): ?array
    {
        $out = ['hooks' => [], 'triggers' => []];
        $seen = false;
        foreach (DocsApplier::repositories($module) as $url => $roots) {
            $meta = $this->store->meta($url);
            if (null === $meta) {
                continue;
            }
            $seen = true;
            foreach (array_keys($meta['files'] ?? []) as $path) {
                if (!preg_match(DocsFetcher::CODE_FILE, $path, $m) || !\in_array(rtrim(substr($path, 0, \strlen($path) - \strlen($m[2])), '/'), array_map(static fn ($r) => rtrim($r, '/'), $roots), true)) {
                    continue;
                }
                if ($this->map->isCoreTriggerFile($path)) {
                    continue; // a full copy of Dolibarr: the triggers of the core
                }
                $php = $this->store->read($url, $path) ?? '';
                $where = DocsExtension::bases($url, (string) ($meta['commit'] ?? 'HEAD'), '')['blob'].$path;
                if (str_starts_with(strtolower($m[2]), 'class/')) {
                    foreach (HookTriggerParser::hooks($php) as $h) {
                        $out['hooks'][$h] ??= $where;
                    }
                } else {
                    foreach (HookTriggerParser::triggers($php, $this->map->isTrigger(...)) as $t) {
                        if ($this->map->isTrigger($t)) { // the triggers of Dolibarr (not the codes of a module's own events)
                            $out['triggers'][$t] ??= $where;
                        }
                    }
                }
            }
        }
        ksort($out['hooks']);
        ksort($out['triggers']);

        return $seen ? $out : null;
    }

    /** The links of a module to the features of its hooks and triggers; @return int links now */
    private function link(Module $module, array $found): int
    {
        $wanted = [];
        foreach ($found['hooks'] as $method => $file) {
            $wanted[] = [$this->map->hook($method), CoverageOrigin::Hook, $file];
        }
        foreach ($found['triggers'] as $code => $file) {
            if (null !== ($t = $this->map->trigger($code))) {
                $wanted[] = [$t, CoverageOrigin::Trigger, $file];
            }
        }
        $existing = [];
        foreach ($module->getCoverages() as $c) {
            if (\in_array($c->getOrigin(), [CoverageOrigin::Hook, CoverageOrigin::Trigger], true)) {
                $existing[$c->getFeature()->getRef()] = $c;
            }
        }
        $keep = [];
        foreach ($wanted as [$def, $origin, $file]) {
            $feature = $this->feature($def);
            $keep[$def['ref']] = true;
            $c = $existing[$def['ref']] ?? null;
            if (null === $c) {
                // another link to the same feature (declared, documentation, human) already says it
                foreach ($module->getCoverages() as $other) {
                    if ($other->getFeature() === $feature) {
                        continue 2;
                    }
                }
                $c = new Coverage($module, $feature, CoverageDegree::Complete, $origin);
                $module->addCoverage($c);
                $this->em->persist($c);
            }
            if ($c->isCollectorOwned() && $c->getEvidence() !== $file) {
                $c->setEvidence($file);
            }
        }
        foreach ($existing as $ref => $c) {
            if (!isset($keep[$ref]) && $c->isCollectorOwned()) {
                $module->getCoverages()->removeElement($c);
                $this->em->remove($c);
            }
        }

        return \count($keep);
    }

    private function feature(array $def): Feature
    {
        $f = $this->features[$def['ref']] ?? null;
        if (null === $f) {
            $f = (new Feature($def['ref'], $def['label']))->setOrigin(Feature::ORIGIN_TECHNICAL);
            $this->em->persist($f);
            $this->features[$def['ref']] = $f;
        }
        if ($f->getLabelFr() !== $def['label']) {
            $f->setLabelFr($def['label']);
        }
        if ($f->getDomain() !== $def['domain']) {
            $f->setDomain($def['domain']);
        }
        if ($f->getDescription() !== $def['description']) {
            $f->setDescription($def['description']);
        }

        return $f;
    }
}
