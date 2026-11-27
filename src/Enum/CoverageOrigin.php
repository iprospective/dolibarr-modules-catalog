<?php

namespace App\Enum;

/** Who asserted a coverage: a collector, an LLM classification or a human. */
enum CoverageOrigin: string
{
    case Auto = 'auto';
    case Llm = 'llm';
    case Human = 'human';
}
