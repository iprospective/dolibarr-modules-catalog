<?php

namespace App\Code;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Our GitLab, for the private copies of the repositories of third-party modules (RM4162): the subgroups
 * of their owners and the projects, under the group the token of the tool is limited to. A copy is a
 * repository kept, not a project to work in: no CI (it would run third-party code on our runners), no
 * issues, merge requests, wiki, nor packages. The token is read from the configuration, never shown.
 */
final class GitlabCopies
{
    /** @var array<string, int> group full path => id */
    private array $groups = [];

    public function __construct(
        private readonly HttpClientInterface $http,
        #[Autowire('%env(default::GITLAB_URL)%')] private readonly string $url,
        #[Autowire('%env(default::GITLAB_THIRDPARTY_TOKEN)%')] private readonly string $token,
        #[Autowire('%env(default::GITLAB_THIRDPARTY_GROUP)%')] private readonly string $group,
    ) {
    }

    public function configured(): bool
    {
        return '' !== $this->url && '' !== $this->token && '' !== $this->group;
    }

    /** « dolibarr/thirdparty/modules/<owner>/<repository> », GitLab paths made safe */
    public function path(string $kind, string $owner, string $repo): string
    {
        return $this->group.'/'.('fork' === $kind ? 'forks' : 'modules').'/'.self::slug($owner).'/'.self::slug($repo);
    }

    /** The id of a project, null when it does not exist. */
    public function project(string $path): ?int
    {
        $r = $this->request('GET', '/projects/'.rawurlencode($path));

        return 200 === $r['status'] ? (int) $r['body']['id'] : null;
    }

    /**
     * Creates the project as an import of the repository by GitLab itself (it clones from the forge;
     * nothing is downloaded here), in the subgroup of its owner, created when missing.
     *
     * @return int the id of the project
     */
    public function import(string $path, string $sourceUrl, string $description): int
    {
        $namespace = $this->ensureGroup(\dirname($path));
        $r = $this->request('POST', '/projects', [
            'name' => basename($path), 'path' => basename($path), 'namespace_id' => $namespace, 'visibility' => 'private',
            'import_url' => $sourceUrl, 'description' => mb_substr($description, 0, 2000),
            'builds_access_level' => 'disabled', 'issues_access_level' => 'disabled', 'merge_requests_access_level' => 'disabled',
            'wiki_access_level' => 'disabled', 'snippets_access_level' => 'disabled', 'packages_enabled' => false,
            'container_registry_access_level' => 'disabled', 'pages_access_level' => 'disabled', 'environments_access_level' => 'disabled',
            'feature_flags_access_level' => 'disabled', 'releases_access_level' => 'disabled', 'infrastructure_access_level' => 'disabled',
            'monitor_access_level' => 'disabled', 'model_experiments_access_level' => 'disabled', 'model_registry_access_level' => 'disabled',
            'requirements_access_level' => 'disabled', 'security_and_compliance_access_level' => 'disabled', 'analytics_access_level' => 'disabled',
            'service_desk_enabled' => false, 'emails_enabled' => false, 'shared_runners_enabled' => false, 'auto_devops_enabled' => false,
        ]);
        if (201 !== $r['status']) {
            throw new \RuntimeException('création refusée ('.$r['status'].') : '.self::message($r['body']));
        }

        return (int) $r['body']['id'];
    }

    /** « none », « scheduled », « started », « finished », « failed » — and the error of a failed one. */
    public function importStatus(int $id): array
    {
        $r = $this->request('GET', '/projects/'.$id.'/import');

        return [(string) ($r['body']['import_status'] ?? 'unknown'), isset($r['body']['import_error']) ? (string) $r['body']['import_error'] : null];
    }

    /** Ties a fork to the project it comes from (GitLab then knows the network); false when it may not. */
    public function markFork(int $fork, int $origin): bool
    {
        return \in_array($this->request('POST', '/projects/'.$fork.'/fork/'.$origin)['status'], [200, 201], true);
    }

    private function ensureGroup(string $fullPath): int
    {
        if (isset($this->groups[$fullPath])) {
            return $this->groups[$fullPath];
        }
        $r = $this->request('GET', '/groups/'.rawurlencode($fullPath));
        if (200 !== $r['status']) {
            $parent = $this->ensureGroup(\dirname($fullPath));
            $r = $this->request('POST', '/groups', ['name' => basename($fullPath), 'path' => basename($fullPath), 'parent_id' => $parent, 'visibility' => 'private']);
            if (201 !== $r['status']) {
                throw new \RuntimeException('groupe '.$fullPath.' non créé ('.$r['status'].') : '.self::message($r['body']));
            }
        }

        return $this->groups[$fullPath] = (int) $r['body']['id'];
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function request(string $method, string $path, ?array $body = null): array
    {
        $options = ['headers' => ['PRIVATE-TOKEN' => $this->token], 'timeout' => 60];
        null !== $body && $options['json'] = $body;
        $r = $this->http->request($method, rtrim($this->url, '/').'/api/v4'.$path, $options);
        $status = $r->getStatusCode();

        return ['status' => $status, 'body' => json_decode($r->getContent(false), true) ?: []];
    }

    /** a GitLab path: letters, digits, « _ . - », never two signs in a row, not starting nor ending with one, nor « .git » */
    public static function slug(string $s): string
    {
        $s = strtolower(preg_replace('/[^A-Za-z0-9_.-]+/', '-', $s) ?? $s);
        $s = preg_replace('/[-_.]{2,}/', '-', $s) ?? $s; // no two signs in a row (« dolibarr--signature »)
        $s = trim(preg_replace('/\.(git|atom)$/', '', $s) ?? $s, '-_.');

        return '' !== $s ? $s : 'x';
    }

    private static function message(array $body): string
    {
        return mb_substr(json_encode($body['message'] ?? $body['error'] ?? $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '', 0, 300);
    }
}
