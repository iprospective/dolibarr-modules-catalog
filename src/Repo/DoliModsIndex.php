<?php

namespace App\Repo;

use App\Code\CodeMirror;
use App\Entity\Module;
use App\Entity\SourceCode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The index of the catalogue for the Dolibarr module MMI DoliMods (format DoliMods 1, see the documentation
 * of the module): the modules whose code sits at the root of a public git repository, with the URL of that
 * repository — the original one, never a copy —, its default branch as the « dev » channel and its version
 * tags as the releases. Read from the local mirror of the code, nothing asked to the forges. Written to a
 * file (a cache) by write(), again after each collection or batch (app:quality:compute).
 */
final class DoliModsIndex
{
    /** releases kept per module, the most recent first */
    private const TAGS = 10;

    /** @var array<int, array<string, array{ref: string, fr: string, en?: string}>> module id => features, during build() */
    private array $features = [];
    /** @var array<int, array<string, int>> module id => domain (top level) => features in it, during build() */
    private array $domains = [];
    /** @var array<int, array{depends?: array, conflicts?: array}> module id => dependencies and conflicts, during build() */
    private array $links = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CodeMirror $mirror,
        private readonly UrlGeneratorInterface $urls,
        private readonly \App\Catalog\DomainTaxonomy $taxonomy,
        private readonly ForkFamily $family,
        #[Autowire('%kernel.project_dir%/var/repo/%kernel.environment%/index.json')]
        private readonly string $file,
        /** where the links of the index lead: the public site (dolimods.org), whatever the environment that builds it */
        #[Autowire('%env(default:default_public_url:DOLIMODS_PUBLIC_URL)%')]
        private readonly string $publicUrl = '',
    ) {
    }

    /**
     * Notes again the branches and tags of every repository the index could hold (one ls-remote each, no
     * object fetched) — for mirrors made before their tags were noted.
     *
     * @return int repositories noted
     */
    public function refreshRefs(?callable $progress = null): int
    {
        $n = 0;
        $urls = $this->em->getConnection()->fetchFirstColumn("SELECT DISTINCT c.repository FROM source_code c JOIN module_source s ON s.id = c.source_id JOIN module m ON m.id = s.module_id WHERE c.path = '' AND NOT m.core AND c.commit IS NOT NULL AND c.repository LIKE 'https://%'");
        foreach ($urls as $i => $url) {
            if ($this->mirror->noteRefs((string) $url)) {
                ++$n;
            }
            if (null !== $progress) {
                $progress($i + 1, \count($urls));
            }
        }

        return $n;
    }

    public function file(): string
    {
        return $this->file;
    }

    /**
     * Builds the index and writes it (atomically).
     *
     * @return array{modules: int, releases: int, skipped: int}
     */
    public function write(): array
    {
        $index = $this->build();
        @mkdir(\dirname($this->file), 0775, true);
        file_put_contents($this->file.'.tmp', json_encode($index['index'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        rename($this->file.'.tmp', $this->file);
        // the families an administrator has to decide (D092): read by the administration page
        file_put_contents($this->familiesFile(), json_encode($index['families'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");

        return $index['stats'];
    }

    /** The families waiting for an administrator, written with the index. */
    public function familiesFile(): string
    {
        return \dirname($this->file).'/families-to-decide.json';
    }

    /** @return list<array{key: string, name: string, original: ?string, suggestion: array{url: string, version: ?string, committed: ?string, active: bool}, candidates: int, newer_elsewhere: ?string}> */
    public function familiesToDecide(): array
    {
        $data = is_file($this->familiesFile()) ? json_decode((string) file_get_contents($this->familiesFile()), true) : null;

        return \is_array($data) ? $data : [];
    }

    /**
     * @return array{index: array, stats: array{modules: int, releases: int, skipped: int}, families: list<array>}
     */
    public function build(): array
    {
        // the candidates: a module of the catalogue, its code at the root of a repository mirrored on its own
        // (a fork reads through its family: not a repository of its own to install from)
        $byName = [];
        $skipped = 0;
        $rows = $this->em->createQueryBuilder()
            ->select('c', 's', 'm')->from(SourceCode::class, 'c')->join('c.source', 's')->join('s.module', 'm')
            ->where("c.path = ''")->andWhere('m.core = false')->andWhere('m.forkOnly = false')->andWhere('c.commit IS NOT NULL')
            ->getQuery()->getResult();
        $toDecide = [];
        foreach ($rows as $code) {
            /** @var SourceCode $code */
            $module = $code->getSource()->getModule();
            $family = $this->family->of($module);
            if (!isset($toDecide[$module->getModuleKey()]) && ForkFamily::needsDecision($family)) {
                $sug = $family['repos'][$family['suggestion']];
                $toDecide[$module->getModuleKey()] = [
                    'key' => $module->getModuleKey(), 'name' => $module->getName(),
                    'original' => array_key_first(array_filter($family['repos'], static fn ($r) => $r['original'])),
                    'suggestion' => ['url' => $sug['url'], 'version' => $sug['version'], 'committed' => $sug['committed']?->format('Y-m-d'), 'active' => $sug['active']],
                    'candidates' => \count(array_filter($family['repos'], static fn ($r) => !$r['original'] && $r['installable'] && !$r['stale'])),
                    'newer_elsewhere' => $family['newer_elsewhere'],
                ];
            }
            $url = $code->getRepository();
            if (!preg_match('/^mod[A-Za-z0-9_]+$/', (string) $module->getClassName())) {
                ++$skipped;
                continue;
            }
            // the repository the family of the module follows (D092): its active original, else its most
            // active fork, or the one an administrator chose; an abandoned original is no longer offered
            if ($this->family->of($module)['reference'] !== $url) {
                ++$skipped;
                continue;
            }
            $name = Module::keyFromClassName((string) $module->getClassName());
            // one entry per name of module: the best scored module of the catalogue, then the most recent commit
            $prev = $byName[$name] ?? null;
            $rank = static fn (SourceCode $c, Module $m) => [$m->getQualityScore() ?? -1, ($c->getCommittedAt() ?? new \DateTimeImmutable('@0'))->getTimestamp()];
            if (null !== $prev && $rank($prev[0], $prev[1]) >= $rank($code, $module)) {
                continue;
            }
            $byName[$name] = [$code, $module];
        }
        ksort($byName);

        // the features each module covers, under the label of their class (what a search reads)
        $this->features = [];
        $sql = "SELECT c.module_id, r.ref, r.label_fr, r.label_en, r.domain FROM coverage c JOIN feature f ON f.id = c.feature_id JOIN feature r ON r.id = COALESCE(f.canonical_id, f.id)
            WHERE c.degree IN ('complete', 'partial') ORDER BY c.module_id, r.importance DESC NULLS LAST, r.label_fr";
        foreach ($this->em->getConnection()->fetchAllAssociative($sql) as $r) {
            $this->features[(int) $r['module_id']][$r['ref']] ??= array_filter(['ref' => $r['ref'], 'fr' => $r['label_fr'], 'en' => $r['label_en']]);
            if (null !== $r['domain'] && '' !== $r['domain']) {
                $root = explode('/', (string) $r['domain'])[0];
                $this->domains[(int) $r['module_id']][$root] = ($this->domains[(int) $r['module_id']][$root] ?? 0) + 1;
            }
        }
        // what each module depends on and conflicts with (keys of modules), those of the core marked
        $core = array_fill_keys(array_map('strtolower', $this->em->getConnection()->fetchFirstColumn('SELECT module_key FROM module WHERE core')), true);
        $this->links = [];
        foreach ($this->em->getConnection()->fetchAllAssociative("SELECT module_id, type, lower(target_key) AS k FROM module_dependency WHERE type IN ('depends', 'conflictwith') ORDER BY module_id, target_key") as $r) {
            $this->links[(int) $r['module_id']]['depends' === $r['type'] ? 'depends' : 'conflicts'][$r['k']] = ['name' => $r['k']] + (isset($core[$r['k']]) ? ['core' => true] : []);
        }
        $modules = [];
        $releases = 0;
        foreach ($byName as $name => [$code, $module]) {
            $entry = $this->entry($name, $code, $module);
            if (null === $entry) {
                ++$skipped;
                continue;
            }
            $releases += \count($entry['releases'] ?? []);
            $modules[] = $entry;
        }

        return [
            'index' => [
                'dolimods' => 1,
                'name' => 'dolimods.org',
                'url' => $this->link('home', []),
                'generated_at' => date(DATE_ATOM),
                'modules' => $modules,
            ],
            'stats' => ['modules' => \count($modules), 'releases' => $releases, 'skipped' => $skipped, 'to_decide' => \count($toDecide)],
            'families' => array_values($toDecide),
        ];
    }

    /** @return array|null the module in the index, null when its mirror cannot say where it is */
    private function entry(string $name, SourceCode $code, Module $module): ?array
    {
        $url = $code->getRepository();
        $branch = $this->family->defaultBranch($url);
        $head = $this->mirror->head($url);
        if ('' === $branch || null === $head) {
            return null;
        }
        // the version its code declares (the descriptor at the head of the repository), else the catalogue's
        $version = $this->family->codeVersion($url, (string) $module->getClassName()) ?? $module->getLatestRelease()?->getVersion();
        $entry = [
            'name' => $name,
            'class' => $module->getClassName(),
            'numero' => $module->getNumero(),
            'label' => $module->getName(),
            'description' => self::text((string) $module->getDescription(), 1500),
            'homepage' => $this->link('module_show', ['key' => $module->getModuleKey()]),
            'git' => ['url' => preg_replace('#\.git$#', '', $url).'.git'],
        ];
        $editor = $module->getEditor()?->getName() ?? $module->getEditorName();
        if (null !== $editor && '' !== trim(strip_tags($editor))) {
            $entry['editor'] = ['name' => trim(strip_tags($editor))];
        }
        // the domains of its features (ventes, stock, rh…), the main one first: a criterion of the search
        $domains = $this->domains[(int) $module->getId()] ?? [];
        arsort($domains);
        if ([] !== $domains) {
            $entry['domains'] = array_map(fn ($d) => ['code' => $d, 'label' => $this->taxonomy->label($d, false)], \array_slice(array_keys($domains), 0, 3));
        }
        if (null !== $module->getCategory() && '' !== trim((string) $module->getCategory())) {
            $entry['category'] = trim((string) $module->getCategory());
        }
        foreach (['depends', 'conflicts'] as $k) {
            $list = array_values(array_filter($this->links[(int) $module->getId()][$k] ?? [], static fn ($d) => $d['name'] !== $name));
            if ([] !== $list) {
                $entry[$k] = $list;
            }
        }
        $features = array_values($this->features[(int) $module->getId()] ?? []);
        if ([] !== $features) {
            $entry['features'] = \array_slice($features, 0, 40);
        }
        // popularity (as on the catalogue: stars and forks of its own repositories, forks left out; members' ratings)
        // and the quality score of the catalogue (0-100)
        $stars = $forks = 0;
        foreach ($module->getSources() as $src) {
            if (\in_array($src->getType()->value, ['github', 'forge'], true) && !$src->isFork()) {
                $stars += (int) ($src->getPayload()['stars'] ?? 0);
                $forks += (int) ($src->getPayload()['forks'] ?? 0);
            }
        }
        $entry['popularity'] = array_filter(['stars' => $stars, 'forks' => $forks], static fn ($n) => $n > 0);
        if ($module->getRatingCount() > 0) {
            $entry['popularity']['rating'] = ['average' => round((float) $module->getRatingAvg(), 1), 'count' => $module->getRatingCount()];
        }
        if ([] === $entry['popularity']) {
            unset($entry['popularity']);
        }
        if (null !== $module->getQualityScore()) {
            $entry['quality'] = ['score' => $module->getQualityScore(), 'url' => $this->link('quality_help', [])];
        }
        if (null !== $module->getLicense() && '' !== $module->getLicense()) {
            $entry['license'] = $module->getLicense();
        }
        if (null !== $module->getDolibarrMin() || null !== $module->getDolibarrMax()) {
            $entry['dolibarr'] = array_filter(['min' => null !== $module->getDolibarrMin() ? $module->getDolibarrMin().'.0' : null, 'max' => null !== $module->getDolibarrMax() ? (string) $module->getDolibarrMax() : null]);
        }
        // releases: the version tags noted by the mirror (it keeps no tag itself), the highest first
        $list = [];
        $tags = array_filter($this->mirror->tags($url), static fn ($t) => (bool) preg_match('/^v?\d+(\.\d+){0,3}([.-][A-Za-z0-9]+)?$/', (string) $t), ARRAY_FILTER_USE_KEY);
        uksort($tags, static fn ($a, $b) => version_compare(ltrim((string) $b, 'vV'), ltrim((string) $a, 'vV')));
        // a tag of a major version below the one of its code is stale (an old tag left behind: 1.2 when
        // the code says 3.10): installing it would bring back a years-old module
        $tags = array_filter($tags, static fn ($t) => !self::stale((string) $t, $version), ARRAY_FILTER_USE_KEY);
        foreach (\array_slice($tags, 0, self::TAGS, true) as $tag => $commit) {
            $list[] = ['version' => ltrim((string) $tag, 'vV'), 'ref' => (string) $tag, 'commit' => $commit];
        }
        if ([] !== $list) {
            $entry['releases'] = $list;
        }
        $entry['channels'] = ['dev' => ['ref' => $branch, 'commit' => $head, 'version' => (string) ($version ?? '')]];
        $entry['default_channel'] = [] !== $list ? 'stable' : 'dev';

        return $entry;
    }

    /** True when a version tag has a major version below the one the code of the module declares. */
    public static function stale(string $tag, ?string $version): bool
    {
        if (null === $version || !preg_match('/^v?(\d+)/i', $tag, $t) || !preg_match('/^v?(\d+)/i', trim($version), $v)) {
            return false;
        }

        return (int) $t[1] < (int) $v[1];
    }

    /** An absolute link to the public site (DOLIMODS_PUBLIC_URL), else to this one. */
    private function link(string $route, array $params): string
    {
        if ('' === $this->publicUrl) {
            return $this->urls->generate($route, $params, UrlGeneratorInterface::ABSOLUTE_URL);
        }

        return rtrim($this->publicUrl, '/').$this->urls->generate($route, $params, UrlGeneratorInterface::ABSOLUTE_PATH);
    }

    /** Plain text: no markup, blank lines folded, cut on a word. */
    private static function text(string $html, int $max): string
    {
        $t = trim((string) preg_replace(['/<(br|p|li|div)[^>]*>/i', '/[ \t]+/', '/\n\s*\n+/'], ["\n", ' ', "\n\n"], html_entity_decode(strip_tags($html, '<br><p><li><div>'), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $t = trim(strip_tags($t));
        if (mb_strlen($t) <= $max) {
            return $t;
        }
        $cut = mb_substr($t, 0, $max);

        return rtrim(mb_substr($cut, 0, (int) (mb_strrpos($cut, ' ') ?: $max))).' …';
    }

    private function git(string $dir, array $args): string
    {
        $p = new Process(['git', '-C', $dir, ...$args], null, ['GIT_TERMINAL_PROMPT' => '0', 'GIT_NO_LAZY_FETCH' => '1']);
        $p->setTimeout(60);
        $p->run();

        return $p->isSuccessful() ? trim($p->getOutput()) : '';
    }
}
