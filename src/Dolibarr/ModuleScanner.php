<?php

namespace App\Dolibarr;

use Symfony\Component\Finder\Finder;

/**
 * Finds module descriptors (<module>/core/modules/mod*.class.php) under one or
 * more directories. A descriptor sitting in Dolibarr's own htdocs (next to
 * main.inc.php) is a core module.
 */
final class ModuleScanner
{
    private const EXCLUDED_DIRS = ['vendor', 'node_modules', '.git', 'build', 'tmp', 'documents', 'includes'];

    /**
     * @param string[] $roots
     *
     * @return iterable<array{descriptor: string, moduleRoot: string, core: bool, coreVersion: ?string}>
     */
    public function scan(array $roots): iterable
    {
        foreach ($roots as $root) {
            if (!is_dir($root)) {
                throw new \InvalidArgumentException(sprintf('Not a directory: %s', $root));
            }
            $finder = (new Finder())
                ->files()
                ->in($root)
                ->path('#(^|/)core/modules/[^/]+$#')
                ->name('/^mod[A-Za-z0-9_]+\.class\.php$/')
                ->exclude(self::EXCLUDED_DIRS)
                ->ignoreVCS(true)
                ->ignoreUnreadableDirs(true)
                ->followLinks(false)
                ->sortByName();

            foreach ($finder as $file) {
                $descriptor = $file->getRealPath() ?: $file->getPathname();
                $moduleRoot = \dirname($descriptor, 3);
                $core = is_file($moduleRoot.'/main.inc.php');

                yield [
                    'descriptor' => $descriptor,
                    'moduleRoot' => $moduleRoot,
                    'core' => $core,
                    'coreVersion' => $core ? $this->coreVersion($moduleRoot) : null,
                ];
            }
        }
    }

    /** @var array<string, ?string> */
    private array $coreVersions = [];

    /** Reads DOL_VERSION from htdocs/filefunc.inc.php (static read, never included). */
    private function coreVersion(string $htdocs): ?string
    {
        if (!array_key_exists($htdocs, $this->coreVersions)) {
            $code = @file_get_contents($htdocs.'/filefunc.inc.php');
            $this->coreVersions[$htdocs] = false !== $code && preg_match("/define\\(\s*'DOL_VERSION'\s*,\s*'([^']+)'/", $code, $m) ? $m[1] : null;
        }

        return $this->coreVersions[$htdocs];
    }
}
