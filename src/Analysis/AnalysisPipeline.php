<?php

namespace App\Analysis;

use App\Docs\DocsApplier;
use App\Docs\RawStore;
use App\Entity\Module;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The analysis of the modules (RM3986): for each module, every step (AnalysisStep) reads it and fills
 * a report, then every sink (AnalysisSink) stores the report. Steps and sinks are plugged in by
 * implementing the interface: hooks and triggers, good practices of the code… Nothing is ever run:
 * the code is read as text.
 */
final class AnalysisPipeline
{
    /**
     * @param iterable<AnalysisStep> $steps
     * @param iterable<AnalysisSink> $sinks
     */
    public function __construct(
        private readonly RawStore $store,
        #[AutowireIterator('app.analysis_step')] private readonly iterable $steps,
        #[AutowireIterator('app.analysis_sink')] private readonly iterable $sinks,
    ) {
    }

    public function subject(Module $module): ModuleSubject
    {
        $repositories = [];
        foreach (DocsApplier::repositories($module) as $url => $roots) {
            if (null !== $meta = $this->store->meta($url)) {
                $repositories[$url] = ['commit' => (string) ($meta['commit'] ?? 'HEAD'), 'roots' => $roots, 'files' => array_keys($meta['files'] ?? [])];
            }
        }

        return new ModuleSubject($module, $repositories, $this->store);
    }

    /** @return AnalysisReport|null null: nothing of the module to read (no repository in the raw store) */
    public function run(Module $module): ?AnalysisReport
    {
        $subject = $this->subject($module);
        if (!$subject->hasRepository()) {
            return null;
        }
        $report = new AnalysisReport();
        foreach ($this->steps as $step) {
            $step->analyse($subject, $report);
        }
        foreach ($this->sinks as $sink) {
            $sink->store($subject, $report);
        }

        return $report;
    }

    /** @return array<string, int|string> */
    public function finish(): array
    {
        $figures = [];
        foreach ($this->sinks as $sink) {
            $figures += $sink->finish();
        }

        return $figures;
    }

    /** @return list<string> class names of the steps, in order */
    public function steps(): array
    {
        $out = [];
        foreach ($this->steps as $step) {
            $out[] = $step::class;
        }

        return $out;
    }
}
