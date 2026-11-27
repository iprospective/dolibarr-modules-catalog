<?php

namespace App\Enum;

/** Relation declared by a module descriptor towards another module. */
enum DependencyType: string
{
    case Depends = 'depends';
    case RequiredBy = 'requiredby';
    case ConflictWith = 'conflictwith';

    public function label(): string
    {
        return match ($this) {
            self::Depends => 'dépend de',
            self::RequiredBy => 'requis par',
            self::ConflictWith => 'en conflit avec',
        };
    }
}
