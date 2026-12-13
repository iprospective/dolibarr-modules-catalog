<?php

namespace App\Command;

use App\Editor\EditorNames;
use App\Entity\Editor;
use App\Entity\Module;
use App\Enum\SourceType;
use App\Repository\EditorRepository;
use App\Repository\ModuleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Groups the editor names of the (non-core) modules into editors: same
 * normalized name, or same website, means same editor. Rebuildable: an
 * existing editor sharing a spelling is reused (stable slug), human-entered
 * fields are kept, modules are re-linked.
 */
#[AsCommand(name: 'app:editors:build', description: 'Construit les fiches éditeurs à partir des modules (regroupement des graphies, site, pays, GitHub).')]
final class EditorsBuildCommand extends Command
{
    public function __construct(
        private readonly ModuleRepository $modules,
        private readonly EditorRepository $editors,
        private readonly EntityManagerInterface $em,
        private readonly \App\Editor\EditorMembers $members,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Afficher les regroupements sans écrire');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        // union-find over "name:<key>" and "host:<host>" nodes
        $parent = [];
        $find = function (string $x) use (&$parent, &$find): string {
            $parent[$x] ??= $x;

            return $parent[$x] === $x ? $x : ($parent[$x] = $find($parent[$x]));
        };
        $union = function (string $a, string $b) use (&$parent, $find): void {
            $parent[$find($a)] = $find($b);
        };

        $modulesByNode = [];
        $unattributed = 0;
        foreach ($this->modules->findBy(['core' => false]) as $module) {
            $key = EditorNames::key($module->getEditorName());
            $host = EditorNames::host($module->getEditorUrl());
            if (null === $key && null === $host) {
                ++$unattributed;
                $module->setEditor(null);
                continue;
            }
            $nodes = array_filter(['name:'.$key => null !== $key, 'host:'.$host => null !== $host]);
            $nodes = array_keys($nodes);
            foreach ($nodes as $node) {
                $find($node);
            }
            if (2 === count($nodes)) {
                $union($nodes[0], $nodes[1]);
            }
            $modulesByNode[$nodes[0]][] = $module;
        }

        /** @var array<string, Module[]> $groups */
        $groups = [];
        foreach ($modulesByNode as $node => $list) {
            $root = $find($node);
            $groups[$root] = [...($groups[$root] ?? []), ...$list];
        }

        // the modules each GitHub account publishes (not its forks), by group: an account that publishes
        // mostly the modules of one editor is that editor's, whatever its name (a personal account)
        $published = [];
        // every module an account publishes counts in its total, those without an editor too
        $totals = $this->em->getConnection()->fetchAllKeyValue("SELECT LOWER(payload->>'owner'), COUNT(DISTINCT module_id) FROM module_source WHERE type = 'github' AND payload->>'owner' IS NOT NULL AND COALESCE(payload->>'fork', '') NOT IN ('1', 'true') GROUP BY 1");
        foreach ($groups as $root => $members) {
            foreach ($members as $module) {
                foreach ($module->getSources() as $source) {
                    if (SourceType::Github === $source->getType() && !$source->isFork() && is_string($owner = $source->getPayload()['owner'] ?? null)) {
                        $published[strtolower($owner)][$root][$module->getModuleKey()] = true;
                    }
                }
            }
        }

        // an account named after the editor and a person (« acme-jean ») is a member, not the editor (RM4009)
        $accounts = new \App\Editor\EditorAccounts(array_map(static fn (array $e) => ['id' => (int) $e['id'], 'name' => $e['name'], 'aliases' => json_decode((string) $e['aliases'], true) ?: [], 'website' => $e['website'], 'owners' => json_decode((string) $e['github_owners'], true) ?: []],
            $this->em->getConnection()->fetchAllAssociative('SELECT id, name, aliases, website, github_owners FROM editor')));

        $created = 0;
        $usedSlugs = [];
        foreach ($groups as $root => $members) {
            $names = array_count_values(array_filter(array_map(static fn (Module $m) => null !== EditorNames::key($m->getEditorName()) ? EditorNames::clean($m->getEditorName()) : null, $members)));
            arsort($names);
            $hosts = array_count_values(array_filter(array_map(static fn (Module $m) => EditorNames::host($m->getEditorUrl()), $members)));
            arsort($hosts);
            $mainHost = array_key_first($hosts);
            $name = (string) (array_key_first($names) ?? $mainHost);

            $editor = $this->findExisting(array_keys($names), $mainHost);
            if (null === $editor) {
                $slug = $base = EditorNames::slug($name);
                for ($i = 2; isset($usedSlugs[$slug]) || null !== $this->editors->findOneBySlug($slug); ++$i) {
                    $slug = $base.'-'.$i;
                }
                $editor = new Editor($slug, $name);
                $this->em->persist($editor);
                ++$created;
            }
            $usedSlugs[$editor->getSlug()] = true;
            $editor->setAliases([...$editor->getAliases(), ...array_keys($names)]);
            $editor->propose('name', $name, Editor::ORIGIN_AUTO);
            if (null !== $mainHost) {
                $editor->propose('website', 'https://'.$mainHost, Editor::ORIGIN_AUTO);
                $editor->propose('country', EditorNames::countryFromHost($mainHost), Editor::ORIGIN_AUTO);
            }
            $owners = [];
            foreach ($members as $module) {
                foreach ($module->getSources() as $source) {
                    // the owner of a fork is a contributor of the module, never its publisher
                    if (SourceType::Github === $source->getType() && !$source->isFork() && is_string($source->getPayload()['owner'] ?? null)) {
                        $owners[] = $source->getPayload()['owner'];
                    }
                }
                $module->setEditor($editor);
            }
            // only accounts that ARE the editor (same name or same web host), not third parties hosting a copy
            $editorKeys = array_filter([EditorNames::key($name), ...array_map(EditorNames::key(...), array_keys($names)), null !== $mainHost ? EditorNames::key(strtok($mainHost, '.')) : null]);
            // the accounts of the editor: under its name (same name or same web host), not third parties
            // hosting a copy
            $own = array_filter(array_unique($owners), static function (string $owner) use ($editorKeys, $accounts) {
                if ('member' === ($accounts->account($owner)[1] ?? null)) {
                    return false;
                }
                $key = EditorNames::key($owner);
                foreach ($editorKeys as $k) {
                    if (null !== $key && strlen($key) >= 3 && (str_contains($k, $key) || str_contains($key, $k))) {
                        return true;
                    }
                }

                return false;
            });
            $editor->setGithubOwners(array_values($own));
            // its members (RM3995): personal accounts under another name that publish mostly its modules
            $memberLogins = array_filter(array_diff(array_unique($owners), $own), static fn (string $owner) => self::publishesMostly(\count($published[strtolower($owner)][$root] ?? []), (int) ($totals[strtolower($owner)] ?? 0)));
            $this->members->sync($editor, \App\Entity\EditorMember::PUBLISHES, array_values($memberLogins));

            if ($output->isVerbose() && count($names) > 1) {
                $io->writeln(sprintf('  %s ← %s', $editor->getSlug(), implode(' | ', array_keys($names))));
            }
        }

        if ($input->getOption('dry-run')) {
            $io->note('Simulation : rien n\'est écrit.');
            $this->em->clear();
        } else {
            $this->em->flush();
        }
        $io->success(sprintf('%d éditeur(s) (%d nouveau(x)) ; %d module(s) sans éditeur exploitable.', count($groups), $created, $unattributed));

        return Command::SUCCESS;
    }

    private function findExisting(array $names, ?string $host): ?Editor
    {
        $keys = array_filter(array_map(EditorNames::key(...), $names));
        foreach ($this->editors->findAll() as $editor) {
            foreach ($editor->getAliases() as $alias) {
                if (in_array(EditorNames::key($alias), $keys, true)) {
                    return $editor;
                }
            }
            if (null !== $host && EditorNames::host($editor->getWebsite()) === $host) {
                return $editor;
            }
        }

        return null;
    }

    /**
     * An account publishes this editor's modules (RM3995) when it publishes at least 3 of them and they
     * are at least 80 % of all the modules it publishes (forks aside): a personal account under another
     * name, not a third party hosting a copy, nor an account publishing the modules of several editors.
     */
    public static function publishesMostly(int $mine, int $all): bool
    {
        return $mine >= 3 && $mine >= 0.8 * max($all, $mine);
    }
}
