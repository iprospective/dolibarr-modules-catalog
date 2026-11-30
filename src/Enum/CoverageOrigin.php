<?php

namespace App\Enum;

/**
 * Who asserted a coverage: a collector (declared: features.yml, store), an LLM classification (read
 * in the description or the README), a human, or the code of the module: a hook or a trigger it
 * implements (RM3985).
 */
enum CoverageOrigin: string
{
    case Auto = 'auto';
    case Llm = 'llm';
    case Human = 'human';
    case Hook = 'hook';
    case Trigger = 'trigger';

    public function label(): string
    {
        return match ($this) {
            self::Auto => 'déclarée',
            self::Llm => 'documentation',
            self::Human => 'humain',
            self::Hook => 'hook',
            self::Trigger => 'trigger',
        };
    }
}
