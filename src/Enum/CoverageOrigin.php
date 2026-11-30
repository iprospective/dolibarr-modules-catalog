<?php

namespace App\Enum;

/**
 * Who asserted a coverage: a collector (declared: features.yml, store), an LLM classification (read
 * in the description or the README), a human.
 */
enum CoverageOrigin: string
{
    case Auto = 'auto';
    case Llm = 'llm';
    case Human = 'human';

    public function label(): string
    {
        return match ($this) {
            self::Auto => 'déclarée',
            self::Llm => 'documentation',
            self::Human => 'humain',
        };
    }
}
