<?php

namespace App\Forge;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Reads the module descriptors of a published .zip (SourceForge files…) like
 * GitCliRepositoryFetcher reads a repository: the archive is never extracted, only the
 * descriptor entries are read as text; nothing is executed.
 */
class ArchiveDescriptorReader
{
    private const DESCRIPTOR = '#(^|/)core/modules/mod[A-Za-z0-9_]+\.class\.php$#';
    private const MAX_BYTES = 50 * 1024 * 1024;
    private const MAX_DESCRIPTORS = 60;

    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    /** @return list<array{path: string, descriptor: string, manifest: ?string}> */
    public function fetchDescriptors(string $zipUrl): array
    {
        $file = tempnam(sys_get_temp_dir(), 'dmc-zip-');
        try {
            $response = $this->http->request('GET', $zipUrl, ['timeout' => 120, 'max_redirects' => 5, 'headers' => ['User-Agent' => 'doli-modules-catalog']]);
            $length = (int) ($response->getHeaders()['content-length'][0] ?? 0);
            if ($length > self::MAX_BYTES) {
                throw new \RuntimeException(sprintf('archive trop grosse (%d Mo)', $length >> 20));
            }
            $out = fopen($file, 'w');
            $size = 0;
            foreach ($this->http->stream($response) as $chunk) {
                $size += \strlen($chunk->getContent());
                if ($size > self::MAX_BYTES) {
                    throw new \RuntimeException('archive trop grosse');
                }
                fwrite($out, $chunk->getContent());
            }
            fclose($out);

            return $this->read($file);
        } finally {
            @unlink($file);
        }
    }

    /** @return list<array{path: string, descriptor: string, manifest: ?string}> */
    public function read(string $file): array
    {
        $zip = new \ZipArchive();
        if (true !== $zip->open($file, \ZipArchive::RDONLY)) {
            throw new \RuntimeException('archive zip illisible');
        }
        try {
            $names = [];
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $names[(string) $zip->getNameIndex($i)] = true;
            }
            $out = [];
            foreach (array_keys($names) as $path) {
                if (!preg_match(self::DESCRIPTOR, $path) || preg_match('#(^|/)(vendor|node_modules|includes|build|modulebuilder/template)/#', $path)) {
                    continue;
                }
                $root = \dirname($path, 3);
                $prefix = '.' === $root ? '' : $root.'/';
                if (isset($names[$prefix.'main.inc.php'])) {
                    continue; // a copy of Dolibarr itself
                }
                $out[] = [
                    'path' => $path,
                    'descriptor' => (string) $zip->getFromName($path, 2 * 1024 * 1024),
                    'manifest' => isset($names[$prefix.'docs/features.yml']) ? (string) $zip->getFromName($prefix.'docs/features.yml', 1024 * 1024) : null,
                ];
                if (\count($out) >= self::MAX_DESCRIPTORS) {
                    break;
                }
            }

            return $out;
        } finally {
            $zip->close();
        }
    }
}
