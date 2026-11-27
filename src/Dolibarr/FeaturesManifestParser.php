<?php

namespace App\Dolibarr;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads a module's docs/features.yml (manifest format of mmidevtools, schema 1),
 * extended with an optional `catalog_ref` per feature that maps it onto a
 * feature of the shared reference.
 */
final class FeaturesManifestParser
{
    public const RELATIVE_PATH = 'docs/features.yml';

    /**
     * @return array{module: ?string, version: ?string, dolibarr: ?string, features: list<array{id: string, label_fr: string, label_en: ?string, summary: ?string, status: ?string, since: ?string, deps: string[], catalog_ref: ?string}>}|null
     */
    public function parseFile(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }

        return $this->parseString((string) file_get_contents($path));
    }

    public function parseString(string $yaml): ?array
    {
        try {
            $data = Yaml::parse($yaml);
        } catch (ParseException) {
            return null;
        }
        if (!is_array($data) || !is_array($data['features'] ?? null)) {
            return null;
        }

        $features = [];
        foreach ($data['features'] as $feature) {
            if (!is_array($feature) || !is_string($feature['id'] ?? null) || '' === $feature['id']) {
                continue;
            }
            $title = $feature['title'] ?? null;
            $summary = $feature['summary'] ?? null;
            $features[] = [
                'id' => $feature['id'],
                'label_fr' => $this->localized($title, 'fr') ?? $feature['id'],
                'label_en' => $this->localized($title, 'en'),
                'summary' => $this->localized($summary, 'fr') ?? $this->localized($summary, 'en'),
                'status' => is_string($feature['status'] ?? null) ? $feature['status'] : null,
                'since' => isset($feature['since']) && is_scalar($feature['since']) ? (string) $feature['since'] : null,
                'deps' => array_values(array_filter((array) ($feature['deps'] ?? []), 'is_string')),
                'catalog_ref' => is_string($feature['catalog_ref'] ?? null) ? $feature['catalog_ref'] : null,
            ];
        }

        $compat = is_array($data['compat'] ?? null) ? $data['compat'] : [];

        return [
            'module' => is_string($data['module'] ?? null) ? $data['module'] : null,
            'version' => isset($data['version']) && is_scalar($data['version']) ? (string) $data['version'] : null,
            'dolibarr' => isset($compat['dolibarr']) && is_scalar($compat['dolibarr']) ? (string) $compat['dolibarr'] : null,
            'features' => $features,
        ];
    }

    private function localized(mixed $value, string $lang): ?string
    {
        if (is_string($value)) {
            return 'fr' === $lang ? $value : null;
        }
        if (is_array($value) && is_string($value[$lang] ?? null) && '' !== $value[$lang]) {
            return $value[$lang];
        }

        return null;
    }
}
