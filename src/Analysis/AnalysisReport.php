<?php

namespace App\Analysis;

/**
 * What the steps of the pipeline found about one module (RM3986), handed to the sinks that store it.
 * Steps only add to it; they never write in the database.
 */
final class AnalysisReport
{
    /** @var array<string, array{contexts: list<string>, evidence: string}> hook method => where */
    public array $hooks = [];

    /** @var array<string, string> trigger code => where */
    public array $triggers = [];

    /** @var array<string, array{ok: int, ko: int, samples: list<string>}> rule => results (App\Analysis\CodeRules) */
    public array $checks = [];

    /** PHP files read */
    public int $files = 0;

    /** One place checked for a rule: fine, or not (with where, kept for the 5 first). */
    public function check(string $rule, bool $ok, ?string $where = null): void
    {
        $this->checks[$rule] ??= ['ok' => 0, 'ko' => 0, 'samples' => []];
        ++$this->checks[$rule][$ok ? 'ok' : 'ko'];
        if (!$ok && null !== $where && \count($this->checks[$rule]['samples']) < 5) {
            $this->checks[$rule]['samples'][] = $where;
        }
    }
}
