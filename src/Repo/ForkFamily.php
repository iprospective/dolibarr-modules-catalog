<?php

namespace App\Repo;

use App\Account\AppSettings;
use App\Code\CodeMirror;
use App\Entity\Module;
use App\Entity\SourceCode;
use App\Entity\StatusDecision;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Process\Process;

/**
 * The family of repositories of a module (D092): its original repository and its forks, each tagged
 * original (not a fork), active (a commit within module_active_months) and, for one of them, the
 * « reference » followed — the one the DoliMods index installs from, a fork when the original is
 * abandoned. An administrator may choose the reference (a StatusDecision, kept across reloads).
 */
final class ForkFamily
{
    public const FIELD = 'reference';

    /** @var array<int, array> */
    private array $cache = [];

    public function __construct(private readonly EntityManagerInterface $em, private readonly CodeMirror $mirror)
    {
    }

    /**
     * @return array{reference: ?string, by_admin: bool, repos: array<string, array{url: string, source_id: int, original: bool, active: bool, version: ?string, committed: ?\DateTimeImmutable, installable: bool, stale: bool, unmerged: ?int, status: string}>}
     */
    public function of(Module $module): array
    {
        if (null !== $module->getId() && isset($this->cache[$module->getId()])) {
            return $this->cache[$module->getId()];
        }
        $months = (int) AppSettings::value('module_active_months');
        $limit = new \DateTimeImmutable(sprintf('-%d months', max(1, $months)));
        $repos = [];
        $codes = $this->em->createQueryBuilder()->select('c', 's')->from(SourceCode::class, 'c')->join('c.source', 's')
            ->where('s.module = :m')->andWhere("c.path = ''")->setParameter('m', $module)->getQuery()->getResult();
        foreach ($codes as $code) {
            /** @var SourceCode $code */
            $url = $code->getRepository();
            if (isset($repos[$url])) {
                continue;
            }
            $installable = (bool) preg_match('#^https://#', $url) && null !== $code->getCommit() && $this->mirror->has($url); // its own mirror, or its family's for a fork
            $repos[$url] = [
                'url' => $url,
                'source_id' => (int) $code->getSource()->getId(),
                'original' => !$code->getSource()->isFork(),
                'active' => null !== $code->getCommittedAt() && $code->getCommittedAt() >= $limit,
                'version' => $installable ? $this->codeVersion($url, (string) $module->getClassName()) : null,
                'committed' => $code->getCommittedAt(),
                'installable' => $installable,
                'stale' => false,
            ];
        }
        // stale: a major version behind the most advanced public repository of the family (D092, 28/12) — not
        // behind the catalogue, whose latest version is often a paid one (Dolistore), only signalled
        $best = self::bestVersion(array_column(array_filter($repos, static fn ($r) => $r['installable']), 'version'));
        foreach ($repos as &$r) {
            $r['stale'] = DoliModsIndex::stale((string) ($r['version'] ?? ''), $best);
        }
        unset($r);
        $latest = $module->getLatestRelease()?->getVersion();
        $newer = null !== $latest && null !== $best && DoliModsIndex::stale($best, $latest) ? $latest : null;
        $decision = $this->em->getRepository(StatusDecision::class)->findOneBy(['targetType' => StatusDecision::MODULE, 'targetKey' => $module->getModuleKey(), 'field' => self::FIELD]);
        $chosen = null !== $decision && isset($repos[(string) $decision->getRelatedKey()]) ? (string) $decision->getRelatedKey() : null;
        $reference = $chosen ?? self::choose($repos);
        // old repositories (a major version behind, or no commit for module_active_months): obsolete when all
        // they hold is in the reference (or the suggested fork), abandoned when they keep work not merged
        // into it — commits, features or fixes worth a look (D112)
        $target = $reference ?? self::suggest($repos);
        foreach ($repos as $url => &$r) {
            $r['unmerged'] = null !== $target && $url !== $target && $r['installable'] ? $this->mirror->unmerged($url, $target) : null;
            $r['status'] = self::status($r, $url === $target);
        }
        unset($r);
        $out = ['reference' => $reference, 'by_admin' => null !== $chosen, 'repos' => $repos, 'suggestion' => null === $reference ? self::suggest($repos) : null, 'best' => $best, 'newer_elsewhere' => $newer];

        return null !== $module->getId() ? $this->cache[$module->getId()] = $out : $out;
    }

    /**
     * The reference of a family, computed: its original repository when it is installable and its code
     * is not stale (the most recent one if several). A fork becomes the reference only when an
     * administrator chooses it: the forks found are often personal copies, and the fork that carries
     * the module on (an editor's) is not always among them.
     *
     * @param array<string, array{original: bool, committed: ?\DateTimeImmutable, installable: bool, stale: bool}> $repos
     */
    public static function choose(array $repos): ?string
    {
        $ok = array_filter($repos, static fn ($r) => $r['original'] && $r['installable'] && !$r['stale']);
        uasort($ok, static fn ($a, $b) => ($b['committed']?->getTimestamp() ?? 0) <=> ($a['committed']?->getTimestamp() ?? 0));

        return [] === $ok ? null : (string) array_key_first($ok);
    }

    /**
     * The fork to suggest when the family has no reference (the original gone or stale): the most
     * advanced installable one that is not stale — highest version, then latest commit; versions that
     * are not plain numbers (a date, 2026.06) rank last.
     */
    public static function suggest(array $repos): ?string
    {
        $ok = array_filter($repos, static fn ($r) => !$r['original'] && $r['installable'] && !$r['stale']);
        uasort($ok, static function ($a, $b) {
            [$pa, $pb] = [self::plain($a['version']), self::plain($b['version'])];
            if ($pa !== $pb) {
                return $pb <=> $pa;
            }
            if ($pa && 0 !== ($c = version_compare((string) $b['version'], (string) $a['version']))) {
                return $c;
            }

            return ($b['committed']?->getTimestamp() ?? 0) <=> ($a['committed']?->getTimestamp() ?? 0);
        });

        return [] === $ok ? null : (string) array_key_first($ok);
    }

    /**
     * The state of a repository in its family: reference, active, obsolete (old, nothing of its own that
     * the reference lacks), abandoned (old, but with work not merged into the reference), or old (unknown:
     * not comparable with the reference).
     */
    public static function status(array $r, bool $isTarget): string
    {
        if ($isTarget) {
            return 'reference';
        }
        if (!$r['stale'] && $r['active']) {
            return 'active';
        }
        if (null === ($r['unmerged'] ?? null)) {
            return 'old';
        }

        return $r['unmerged'] > 0 ? 'abandoned' : 'obsolete';
    }

    /** Whether the family waits for an administrator: no reference, a fork to suggest. */
    public static function needsDecision(array $family): bool
    {
        return null === $family['reference'] && null !== ($family['suggestion'] ?? null);
    }

    /** The highest plain version among those given (a date-like 2026.06 is not one). */
    public static function bestVersion(array $versions): ?string
    {
        $best = null;
        foreach ($versions as $v) {
            if (self::plain($v) && (null === $best || version_compare((string) $v, $best) > 0)) {
                $best = (string) $v;
            }
        }

        return $best;
    }

    private static function plain(?string $v): bool
    {
        return null !== $v && (bool) preg_match('/^(\d+)(\.\d+)*$/', $v, $m) && (int) $m[1] < 1000;
    }

    /** The default branch of a repository: its own mirror knows it, a fork asks its forge (ls-remote, no transfer). */
    public function defaultBranch(string $url): string
    {
        $own = 'HEAD' === $this->mirror->ref($url);
        $args = $own ? ['git', '-C', $this->mirror->localPath($url), 'symbolic-ref', '-q', 'HEAD'] : ['git', 'ls-remote', '--symref', $url, 'HEAD'];
        $p = new Process($args, null, ['GIT_TERMINAL_PROMPT' => '0', 'GIT_NO_LAZY_FETCH' => '1']);
        $p->setTimeout(30);
        $p->run();
        if (!$p->isSuccessful()) {
            return '';
        }
        if ($own) {
            return (string) preg_replace('#^refs/heads/#', '', trim($p->getOutput()));
        }

        return preg_match('#^ref:\s+refs/heads/(\S+)\s+HEAD#m', $p->getOutput(), $m) ? $m[1] : '';
    }

    /** The version the descriptor declares at the head of the mirrored repository, null when unreadable. */
    public function codeVersion(string $url, string $class): ?string
    {
        if (!preg_match('/^mod[A-Za-z0-9_]+$/', $class)) {
            return null;
        }
        $p = new Process(['git', '-C', $this->mirror->localPath($url), 'show', $this->mirror->ref($url).':core/modules/'.$class.'.class.php'], null, ['GIT_TERMINAL_PROMPT' => '0', 'GIT_NO_LAZY_FETCH' => '1']);
        $p->setTimeout(60);
        $p->run();
        if ($p->isSuccessful() && preg_match('/\$this->version\s*=\s*[\'"]([0-9][0-9A-Za-z.\-]*)[\'"]/', $p->getOutput(), $m)) {
            return $m[1];
        }

        return null;
    }
}
