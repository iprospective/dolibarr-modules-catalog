<?php

namespace App\Forge;

/** A public project found on a forge: where to read it (git clone or archive) and its metadata. */
final class ForgeProject
{
    public function __construct(
        public readonly string $forge,        // key in forges.yaml
        public readonly string $forgeName,    // "Framagit"
        public readonly string $fullName,     // "owner/project"
        public readonly string $htmlUrl,
        public readonly ?string $cloneUrl,    // git; null when only an archive is published
        public readonly ?string $archiveUrl = null, // a .zip (SourceForge files…)
        public readonly int $stars = 0,
        public readonly ?int $forks = null,
        public readonly bool $fork = false,
        public readonly ?string $forkParent = null,
        public readonly ?string $pushedAt = null,
        public readonly ?string $description = null,
        public readonly bool $archived = false,
        public readonly ?string $owner = null,
    ) {
    }

    /** Stored with each module source. */
    public function payload(): array
    {
        $meta = [
            'forge' => $this->forge,
            'forge_name' => $this->forgeName,
            'repository' => $this->fullName,
            'html_url' => $this->htmlUrl,
            'owner' => $this->owner ?? strtok($this->fullName, '/'),
            'stars' => $this->stars,
            'forks' => $this->forks,
            'pushed_at' => $this->pushedAt,
            'archived' => $this->archived,
            'repo_description' => $this->description,
        ];
        if (null !== $this->archiveUrl) {
            $meta['archive_url'] = $this->archiveUrl;
        }
        if ($this->fork) {
            $meta['fork'] = true;
            $meta['fork_parent'] = $this->forkParent;
        }

        return $meta;
    }
}
