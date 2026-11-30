<?php

namespace App\Analysis\Sink;

use App\Analysis\AnalysisReport;
use App\Analysis\AnalysisSink;
use App\Analysis\ModuleSubject;
use Doctrine\DBAL\Connection;

/** Stores the « surface d'impact » of each module (RM4008) in module_impact; what is no longer found is removed. */
final class ImpactSink implements AnalysisSink
{
    private int $modules = 0;

    public function __construct(private readonly Connection $db)
    {
    }

    public function store(ModuleSubject $subject, AnalysisReport $report): void
    {
        if (0 === $report->files && [] === $report->impacts) {
            return; // nothing read: what was found before stays
        }
        $module = (int) $subject->module()->getId();
        $existing = [];
        foreach ($this->db->fetchAllAssociative('SELECT id, kind, name, element, detail::text AS detail, evidence FROM module_impact WHERE module_id = ?', [$module]) as $row) {
            $existing[$row['kind']."\0".$row['name']] = $row;
        }
        $wanted = [];
        foreach ($report->impacts as $kind => $list) {
            foreach ($list as $name => $i) {
                $detail = [] !== $i['detail'] ? json_encode($i['detail'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;
                $row = ['element' => $i['element'], 'detail' => $detail, 'evidence' => null !== $i['evidence'] ? mb_substr($i['evidence'], 0, 500) : null];
                $key = $kind."\0".$name;
                $wanted[$key] = true;
                if (!isset($existing[$key])) {
                    $this->db->insert('module_impact', ['module_id' => $module, 'kind' => $kind, 'name' => (string) $name] + $row);
                } elseif ($existing[$key]['element'] !== $row['element'] || $existing[$key]['evidence'] !== $row['evidence']
                    || (null === $detail ? null !== $existing[$key]['detail'] : json_decode((string) $existing[$key]['detail'], true) !== $i['detail'])) {
                    $this->db->update('module_impact', $row, ['id' => $existing[$key]['id']]);
                }
            }
        }
        foreach (array_diff_key($existing, $wanted) as $row) {
            $this->db->delete('module_impact', ['id' => $row['id']]);
        }
        [] !== $wanted && ++$this->modules;
    }

    public function finish(): array
    {
        $out = ['avec une surface d\'impact' => $this->modules];
        foreach ($this->db->fetchAllKeyValue('SELECT kind, COUNT(DISTINCT module_id) FROM module_impact GROUP BY kind ORDER BY 2 DESC') as $kind => $n) {
            $out['  '.$kind] = (int) $n;
        }

        return $out;
    }
}
