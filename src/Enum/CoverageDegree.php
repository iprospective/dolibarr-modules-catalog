<?php

namespace App\Enum;

/** How completely a module (or the core, or a PR) implements a feature. */
enum CoverageDegree: string
{
    case Complete = 'complete';
    case Partial = 'partial';
    case Announced = 'announced';
    case Abandoned = 'abandoned';

    /** Weight used by the gap score (1 = fully covered). */
    public function weight(): float
    {
        return match ($this) {
            self::Complete => 1.0,
            self::Partial => 0.5,
            self::Announced => 0.2,
            self::Abandoned => 0.0,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Complete => 'complète',
            self::Partial => 'partielle',
            self::Announced => 'annoncée',
            self::Abandoned => 'abandonnée',
        };
    }

    /** Maps the `status` of a features.yml entry to a coverage degree. */
    public static function fromManifestStatus(?string $status): self
    {
        return match (strtolower((string) $status)) {
            'stable', 'done', 'released' => self::Complete,
            'beta', 'alpha', 'partial' => self::Partial,
            'planned', 'proposed', 'draft' => self::Announced,
            'deprecated', 'removed', 'abandoned' => self::Abandoned,
            default => self::Partial,
        };
    }
}
