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

    /**
     * What the module brings into Dolibarr or touches in it (RM4008): kind (App\Entity\ModuleImpact::KINDS)
     * => name => the element of the core (null: its own), details, where.
     *
     * @var array<string, array<string, array{element: ?string, detail: array<string, mixed>, evidence: ?string}>>
     */
    public array $impacts = [];

    /** PHP files read */
    public int $files = 0;

    /** Something the module brings or touches; the first place found is kept. */
    public function impact(string $kind, string $name, ?string $element, array $detail = [], ?string $evidence = null): void
    {
        $name = mb_substr(trim($name), 0, 200);
        if ('' !== $name) {
            $this->impacts[$kind][$name] ??= ['element' => $element, 'detail' => $detail, 'evidence' => $evidence];
        }
    }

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
