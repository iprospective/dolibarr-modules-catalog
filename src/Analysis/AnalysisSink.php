<?php

namespace App\Analysis;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Where the pipeline stores what the steps found (RM3986): each module's report, then, once every
 * module is done, what is computed over all of them. Any service implementing it is a sink.
 */
#[AutoconfigureTag('app.analysis_sink')]
interface AnalysisSink
{
    public function store(ModuleSubject $subject, AnalysisReport $report): void;

    /** @return array<string, int|string> figures to show at the end */
    public function finish(): array;
}
