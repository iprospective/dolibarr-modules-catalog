<?php

namespace App\Github;

/** Reads the files of a remote git repository (default branch, latest commit). */
interface RepositoryFetcher
{
    /**
     * Returns the descriptors (core/modules/mod*.class.php) of the repository,
     * with the docs/features.yml of their module when present.
     * Copies of Dolibarr's own core (htdocs with main.inc.php) are skipped.
     *
     * @return list<array{path: string, descriptor: string, manifest: ?string}>
     */
    public function fetchDescriptors(string $cloneUrl): array;
}
