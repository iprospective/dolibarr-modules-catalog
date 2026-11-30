<?php

namespace App\Analysis\Sink;

use App\Analysis\AnalysisReport;
use App\Analysis\AnalysisSink;
use App\Analysis\CodeRules;
use App\Analysis\ModuleSubject;
use Doctrine\DBAL\Connection;

/** Stores the good practices checked in the code of each module (RM3986) in module.code_analysis. */
final class CodeQualitySink implements AnalysisSink
{
    private int $analysed = 0;
    private int $scoreSum = 0;
    private int $scored = 0;

    public function __construct(private readonly Connection $db)
    {
    }

    public function store(ModuleSubject $subject, AnalysisReport $report): void
    {
        if (0 === $report->files) {
            $analysis = null; // no code of the module in its repositories (or not read yet)
        } else {
            $score = CodeRules::score($report->checks);
            $analysis = ['commits' => $subject->commits(), 'files' => $report->files, 'score' => $score, 'checks' => $report->checks];
            ++$this->analysed;
            if (null !== $score) {
                $this->scoreSum += $score;
                ++$this->scored;
            }
        }
        $json = null !== $analysis ? json_encode($analysis, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;
        $this->db->executeStatement('UPDATE module SET code_analysis = ? WHERE id = ? AND code_analysis::text IS DISTINCT FROM ?::json::text', [$json, $subject->module()->getId(), $json]);
    }

    public function finish(): array
    {
        return ['code analysé' => $this->analysed, 'note moyenne du code' => $this->scored ? (int) round($this->scoreSum / $this->scored) : '—'];
    }
}
