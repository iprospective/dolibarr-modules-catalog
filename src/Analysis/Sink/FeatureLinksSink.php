<?php

namespace App\Analysis\Sink;

use App\Analysis\AnalysisReport;
use App\Analysis\AnalysisSink;
use App\Analysis\ModuleSubject;
use Doctrine\DBAL\Connection;

/**
 * The classes of features and the hooks / triggers that go with them (RM3985), measured over all the
 * modules whose code was read: a class goes with a trigger when at least 3 of its modules use it, that
 * is at least 30 % of its modules, and 3 times as often as the modules as a whole (lift). A clue for
 * the reader, not a proof that a module has the feature. Links set by a human are left as they are.
 */
final class FeatureLinksSink implements AnalysisSink
{
    public const MIN_MODULES = 3;
    public const MIN_SHARE = 0.3;
    public const MIN_LIFT = 3.0;

    public function __construct(private readonly Connection $db)
    {
    }

    public function store(ModuleSubject $subject, AnalysisReport $report): void
    {
    }

    public function finish(): array
    {
        $out = [];
        foreach (['hook' => 'module_hook', 'trigger' => 'module_trigger'] as $kind => $uses) {
            $table = 'feature_'.$kind;
            $this->db->transactional(function () use ($table, $kind, $uses) {
                $this->db->executeStatement("DELETE FROM $table WHERE origin = 'cooccurrence'");
                $this->db->executeStatement(<<<SQL
                    WITH analysed AS (SELECT id FROM module WHERE code_analysis IS NOT NULL),
                    cls AS (SELECT DISTINCT COALESCE(f.canonical_id, f.id) AS feature_id, c.module_id FROM coverage c JOIN feature f ON f.id = c.feature_id
                            WHERE c.degree IN ('complete', 'partial') AND c.module_id IN (SELECT id FROM analysed)),
                    used AS (SELECT DISTINCT {$kind}_id AS x, module_id FROM $uses WHERE module_id IN (SELECT id FROM analysed)),
                    n AS (SELECT COUNT(*)::float AS n FROM analysed),
                    nc AS (SELECT feature_id, COUNT(*)::float AS n FROM cls GROUP BY 1),
                    nu AS (SELECT x, COUNT(*)::float AS n FROM used GROUP BY 1),
                    pair AS (SELECT cls.feature_id, used.x, COUNT(*) AS n FROM cls JOIN used USING (module_id) GROUP BY 1, 2)
                    INSERT INTO $table (feature_id, {$kind}_id, origin, modules, lift)
                    SELECT p.feature_id, p.x, 'cooccurrence', p.n, ROUND(((p.n / nc.n) / (nu.n / n.n))::numeric, 2)
                    FROM pair p JOIN nc USING (feature_id) JOIN nu USING (x), n
                    WHERE p.n >= :min AND p.n / nc.n >= :share AND (p.n / nc.n) / (nu.n / n.n) >= :lift
                    ON CONFLICT (feature_id, {$kind}_id) DO NOTHING
                    SQL, ['min' => self::MIN_MODULES, 'share' => self::MIN_SHARE, 'lift' => self::MIN_LIFT]);
            });
            $out['liens classe ↔ '.$kind] = (int) $this->db->fetchOne("SELECT COUNT(*) FROM $table");
        }

        return $out;
    }
}
