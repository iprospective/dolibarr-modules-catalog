<?php

namespace App\Classification;

/** Maps a module description onto features of the catalogue referential. */
interface ModuleClassifier
{
    /**
     * @param array<string, string> $referential feature ref => "label — description"
     *
     * @return array{features: list<array{ref: string, degree: string, confidence: float}>, refused: bool, usage: array{input: int, output: int, cache_read: int}}
     */
    public function classify(string $moduleText, array $referential): array;
}
