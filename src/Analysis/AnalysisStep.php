<?php

namespace App\Analysis;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A step of the analysis pipeline (RM3986): reads the module (record, descriptor, listings, code) and
 * adds what it finds to the report. Any service implementing it is a step; its priority
 * (#[AsTaggedItem(priority: …)]) orders them, the highest first.
 */
#[AutoconfigureTag('app.analysis_step')]
interface AnalysisStep
{
    public function analyse(ModuleSubject $subject, AnalysisReport $report): void;
}
