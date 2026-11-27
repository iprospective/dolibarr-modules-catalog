<?php

namespace App\Enum;

enum FeatureLinkType: string
{
    case Includes = 'includes';
    case DependsOn = 'depends_on';
    case AlternativeTo = 'alternative_to';
    /** partial overlap: never an equivalence */
    case Overlaps = 'overlaps';

    public function label(): string
    {
        return match ($this) {
            self::Includes => 'inclut',
            self::DependsOn => 'dépend de',
            self::AlternativeTo => 'alternative à',
            self::Overlaps => 'recoupe',
        };
    }
}
