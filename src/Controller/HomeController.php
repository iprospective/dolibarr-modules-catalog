<?php

namespace App\Controller;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Home page: the catalogue in figures, and shortcuts to what matters for a decision. */
final class HomeController extends AbstractController
{
    #[Route('/', name: 'home')]
    public function index(Connection $db): Response
    {
        $one = static fn (string $sql) => (int) $db->fetchOne($sql);
        $figures = [
            'modules' => $one('SELECT COUNT(*) FROM module WHERE NOT core'),
            'core_modules' => $one('SELECT COUNT(*) FROM module WHERE core'),
            'editors' => $one('SELECT COUNT(DISTINCT editor_id) FROM module WHERE NOT core AND editor_id IS NOT NULL'),
            'people' => $one('SELECT COUNT(*) FROM person'),
            'free' => $one('SELECT COUNT(*) FROM module WHERE NOT core AND price_eur = 0'),
            'paid' => $one('SELECT COUNT(*) FROM module WHERE NOT core AND price_eur > 0'),
            'features' => $one("SELECT COUNT(*) FROM feature WHERE origin <> 'grouped'"),
            'classes' => $one('SELECT COUNT(DISTINCT canonical_id) FROM feature WHERE canonical_id IS NOT NULL'),
            'requested' => $one("SELECT COUNT(*) FROM feature WHERE origin = 'requested'"),
            'prs_unmerged' => $one("SELECT COUNT(*) FROM core_proposal WHERE kind = 'pr' AND state <> 'merged'"),
            'prs_merged' => $one("SELECT COUNT(*) FROM core_proposal WHERE kind = 'pr' AND state = 'merged'"),
            'issues' => $one("SELECT COUNT(*) FROM core_proposal WHERE kind = 'issue'"),
            'issues_open' => $one("SELECT COUNT(*) FROM core_proposal WHERE kind = 'issue' AND state = 'open'"),
        ];
        $sources = $db->fetchAllKeyValue("SELECT type, COUNT(DISTINCT module_id) FROM module_source s JOIN module m ON m.id = s.module_id WHERE NOT m.core GROUP BY type ORDER BY 2 DESC");
        $categories = $db->fetchAllKeyValue('SELECT category, COUNT(*) FROM module WHERE NOT core AND category IS NOT NULL GROUP BY category ORDER BY 2 DESC LIMIT 12');
        // most demanded features implemented by no module (tickets / PR of the core, 👍)
        $gaps = $db->fetchAllAssociative(<<<'SQL'
            SELECT f.ref, f.label_fr, COUNT(DISTINCT l.item_id) AS items, COALESCE(SUM(p.thumbs_up), 0) AS thumbs
            FROM feature f
            JOIN feature_core_link l ON l.feature_id = f.id OR l.feature_id IN (SELECT x.id FROM feature x WHERE x.canonical_id = f.id)
            JOIN core_proposal p ON p.id = l.item_id
            WHERE f.canonical_id IS NULL
              AND NOT EXISTS (SELECT 1 FROM coverage c JOIN feature cf ON cf.id = c.feature_id
                              WHERE (cf.id = f.id OR cf.canonical_id = f.id) AND c.degree IN ('complete', 'partial'))
            GROUP BY f.id, f.ref, f.label_fr
            ORDER BY thumbs DESC, items DESC
            LIMIT 12
            SQL);
        // the most widespread capabilities (classes implemented by the most modules)
        $widespread = $db->fetchAllAssociative(<<<'SQL'
            SELECT f.ref, f.label_fr, COUNT(DISTINCT c.module_id) AS modules
            FROM feature f JOIN feature x ON x.canonical_id = f.id OR x.id = f.id
            JOIN coverage c ON c.feature_id = x.id AND c.degree IN ('complete', 'partial')
            WHERE f.canonical_id IS NULL AND EXISTS (SELECT 1 FROM feature y WHERE y.canonical_id = f.id)
            GROUP BY f.id, f.ref, f.label_fr ORDER BY modules DESC LIMIT 12
            SQL);
        $editors = $db->fetchAllAssociative('SELECT e.slug, e.name, COUNT(m.id) AS n FROM editor e JOIN module m ON m.editor_id = e.id AND NOT m.core GROUP BY e.id ORDER BY n DESC LIMIT 10');
        $recent = $db->fetchAllAssociative(<<<'SQL'
            SELECT m.module_key, m.name, MAX(r.released_at) AS released, e.name AS editor
            FROM module m JOIN module_release r ON r.module_id = m.id LEFT JOIN editor e ON e.id = m.editor_id
            WHERE NOT m.core AND r.released_at IS NOT NULL AND r.released_at <= CURRENT_DATE
            GROUP BY m.id, m.module_key, m.name, e.name ORDER BY released DESC LIMIT 10
            SQL);

        return $this->render('home/index.html.twig', compact('figures', 'sources', 'categories', 'gaps', 'widespread', 'editors', 'recent'));
    }
}
