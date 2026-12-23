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
     * @return array{reference: ?string, by_admin: bool, repos: array<string, array{url: string, source_id: int, original: bool, active: bool, version: ?string, committed: ?\DateTimeImmutable, installable: bool, stale: bool}>}
     */
    public function of(Module $module): array
    {
        if (null !== $module->getId() && isset($this->cache[$module->getId()])) {
            return $this->cache[$module->getId()];
        }
        $months = (int) AppSettings::value('module_active_months');
        $limit = new \DateTimeImmutable(sprintf('-%d months', max(1, $months)));
        $latest = $module->getLatestRelease()?->getVersion();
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
            $version = $installable ? $this->codeVersion($url, (string) $module->getClassName()) : null;
            $repos[$url] = [
                'url' => $url,
                'source_id' => (int) $code->getSource()->getId(),
                'original' => !$code->getSource()->isFork(),
                'active' => null !== $code->getCommittedAt() && $code->getCommittedAt() >= $limit,
                'version' => $version,
                'committed' => $code->getCommittedAt(),
                'installable' => $installable,
                'stale' => DoliModsIndex::stale((string) ($version ?? ''), $latest),
            ];
        }
        $decision = $this->em->getRepository(StatusDecision::class)->findOneBy(['targetType' => StatusDecision::MODULE, 'targetKey' => $module->getModuleKey(), 'field' => self::FIELD]);
        $chosen = null !== $decision && isset($repos[(string) $decision->getRelatedKey()]) ? (string) $decision->getRelatedKey() : null;
        $out = ['reference' => $chosen ?? self::choose($repos), 'by_admin' => null !== $chosen, 'repos' => $repos];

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
     * Whether the family needs an administrator: no reference, but repositories that could be one
     * (forks still active while the original is stale or abandoned).
     */
    public static function needsDecision(array $family): bool
    {
        if (null !== $family['reference']) {
            return false;
        }
        foreach ($family['repos'] as $r) {
            if (!$r['original'] && $r['installable'] && !$r['stale'] && $r['active']) {
                return true;
            }
        }

        return false;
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
