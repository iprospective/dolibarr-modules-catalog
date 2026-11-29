<?php

namespace App\Controller;

use App\Account\Preferences;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Cache\CacheInterface;

/** Home page: the catalogue in figures, and shortcuts to what matters for a decision. */
final class HomeController extends AbstractController
{
    #[Route('/', name: 'home')]
    public function index(Connection $db, #[Target('cache.dashboard')] CacheInterface $cache, \App\Cache\Stamps $stamps): Response
    {
        // the keys carry the stamps of the tables shown (RM3950): a collection refreshes them at once
        $v = $stamps->key(\App\Cache\PageCacheSubscriber::ROUTES['home']);
        // the figures and panels change only with a collection: kept until a table they show changes (5 minutes at most)
        $one = static fn (string $sql) => (int) $db->fetchOne($sql);
        $figures = $cache->get('figures.v4.'.$v, static fn () => [
            'modules' => $one('SELECT COUNT(*) FROM module WHERE NOT core AND NOT fork_only AND (test_flag IS NULL OR test_flag = \'admin:real\')'),
            'forks' => $one("SELECT COUNT(*) FROM module_source WHERE type = 'github' AND (payload->>'fork')::boolean IS TRUE"),
            'core_modules' => $one('SELECT COUNT(*) FROM module WHERE core'),
            'editors' => $one('SELECT COUNT(DISTINCT editor_id) FROM module WHERE NOT core AND NOT fork_only AND editor_id IS NOT NULL AND (test_flag IS NULL OR test_flag = \'admin:real\')'),
            // people, not accounts (RM3976)
            'people' => $one('SELECT COUNT(*) FROM person WHERE owner_id IS NULL'),
            'module_authors' => $one('SELECT COUNT(DISTINCT COALESCE(p.owner_id, p.id)) FROM module_contribution c JOIN person p ON p.id = c.person_id'),
            // free = 0 € in a shop, or published only on public repositories (GitHub, local copies)
            'free' => $one("SELECT COUNT(*) FROM module m WHERE NOT m.core AND (m.test_flag IS NULL OR m.test_flag = 'admin:real') AND (m.price_eur = 0 OR (m.price_eur IS NULL AND NOT EXISTS (SELECT 1 FROM module_source s WHERE s.module_id = m.id AND s.type IN ('dolistore', 'marketplace'))))"),
            'price_unknown' => $one("SELECT COUNT(*) FROM module m WHERE NOT m.core AND (m.test_flag IS NULL OR m.test_flag = 'admin:real') AND m.price_eur IS NULL AND EXISTS (SELECT 1 FROM module_source s WHERE s.module_id = m.id AND s.type IN ('dolistore', 'marketplace'))"),
            'paid' => $one('SELECT COUNT(*) FROM module WHERE NOT core AND price_eur > 0 AND (test_flag IS NULL OR test_flag = \'admin:real\')'),
            'features' => $one("SELECT COUNT(*) FROM feature WHERE origin <> 'grouped'"),
            'classes' => $one('SELECT COUNT(DISTINCT canonical_id) FROM feature WHERE canonical_id IS NOT NULL'),
            'requested' => $one("SELECT COUNT(*) FROM feature WHERE origin = 'requested'"),
            'prs_unmerged' => $one("SELECT COUNT(*) FROM core_proposal WHERE kind = 'pr' AND state <> 'merged'"),
            'prs_merged' => $one("SELECT COUNT(*) FROM core_proposal WHERE kind = 'pr' AND state = 'merged'"),
            'issues' => $one("SELECT COUNT(*) FROM core_proposal WHERE kind = 'issue'"),
            'domains' => $one('SELECT COUNT(DISTINCT domain) FROM feature WHERE domain IS NOT NULL'),
            'top_domains' => $one("SELECT COUNT(DISTINCT split_part(domain, '/', 1)) FROM feature WHERE domain IS NOT NULL"),
            'issues_open' => $one("SELECT COUNT(*) FROM core_proposal WHERE kind = 'issue' AND state = 'open'"),
        ]);
        $shown = Preferences::panels($this->getUser() instanceof User ? $this->getUser() : null);
        // each panel is computed only when the user shows it (account settings)
        $queries = [
            'sources' => static fn () => $db->fetchAllKeyValue("SELECT type, COUNT(DISTINCT module_id) FROM module_source s JOIN module m ON m.id = s.module_id WHERE NOT m.core AND (m.test_flag IS NULL OR m.test_flag = 'admin:real') GROUP BY type ORDER BY 2 DESC"),
            'categories' => static fn () => $db->fetchAllKeyValue('SELECT category, COUNT(*) FROM module WHERE NOT core AND (test_flag IS NULL OR test_flag = \'admin:real\') AND category IS NOT NULL GROUP BY category ORDER BY 2 DESC LIMIT 12'),
            // most demanded features implemented by no module (tickets / PR of the core, 👍).
            // Grouped by class representative (COALESCE(canonical_id, id)): an OR in the join
            // (feature itself OR its members) defeats the indexes and took ~6 s.
            'gaps' => static fn () => $db->fetchAllAssociative(<<<'SQL'
                WITH links AS (
                  SELECT DISTINCT COALESCE(x.canonical_id, x.id) AS rid, l.item_id
                  FROM feature_core_link l JOIN feature x ON x.id = l.feature_id
                ), covered AS (
                  SELECT DISTINCT COALESCE(x.canonical_id, x.id) AS rid
                  FROM coverage c JOIN feature x ON x.id = c.feature_id WHERE c.degree IN ('complete', 'partial')
                )
                SELECT f.ref, f.label_fr, COUNT(*) AS items, COALESCE(SUM(p.thumbs_up), 0) AS thumbs
                FROM links k JOIN feature f ON f.id = k.rid JOIN core_proposal p ON p.id = k.item_id
                WHERE NOT EXISTS (SELECT 1 FROM covered v WHERE v.rid = k.rid)
                GROUP BY f.id, f.ref, f.label_fr
                ORDER BY thumbs DESC, items DESC, f.ref
                LIMIT 12
                SQL),
            // the most widespread capabilities (classes implemented by the most modules)
            'widespread' => static fn () => $db->fetchAllAssociative(<<<'SQL'
                SELECT f.ref, f.label_fr, COUNT(DISTINCT c.module_id) AS modules
                FROM coverage c JOIN feature x ON x.id = c.feature_id JOIN feature f ON f.id = COALESCE(x.canonical_id, x.id)
                WHERE c.degree IN ('complete', 'partial') AND f.canonical_id IS NULL
                  AND EXISTS (SELECT 1 FROM feature y WHERE y.canonical_id = f.id)
                GROUP BY f.id, f.ref, f.label_fr ORDER BY modules DESC, f.ref LIMIT 12
                SQL),
            'editors' => static fn () => $db->fetchAllAssociative('SELECT e.slug, e.name, e.quality_score AS score, COUNT(m.id) AS n FROM editor e JOIN module m ON m.editor_id = e.id AND NOT m.core AND NOT m.fork_only AND (m.test_flag IS NULL OR m.test_flag = \'admin:real\') GROUP BY e.id ORDER BY n DESC LIMIT 10'),
            'recent' => static fn () => $db->fetchAllAssociative(<<<'SQL'
                SELECT m.module_key, m.name, MAX(r.released_at) AS released, e.name AS editor
                FROM module m JOIN module_release r ON r.module_id = m.id LEFT JOIN editor e ON e.id = m.editor_id
                WHERE NOT m.core AND (m.test_flag IS NULL OR m.test_flag = 'admin:real') AND r.released_at IS NOT NULL AND r.released_at <= CURRENT_DATE
                GROUP BY m.id, m.module_key, m.name, e.name ORDER BY released DESC LIMIT 10
                SQL),
            // the best quality scores (see /qualite)
            'quality' => static fn () => $db->fetchAllAssociative(<<<'SQL'
                SELECT m.module_key, m.name, e.name AS editor, m.quality_score AS score, m.rating_avg, m.rating_count
                FROM module m LEFT JOIN editor e ON e.id = m.editor_id
                WHERE NOT m.core AND NOT m.fork_only AND (m.test_flag IS NULL OR m.test_flag = 'admin:real') AND m.quality_score IS NOT NULL
                ORDER BY m.quality_score DESC, m.rating_count DESC, m.name LIMIT 10
                SQL),
            // the most forked: modules published by the most repositories (copies and forks)
            'forked' => static fn () => $db->fetchAllAssociative(<<<'SQL'
                SELECT m.module_key, m.name, e.name AS editor,
                       COUNT(DISTINCT split_part(s.reference, '#', 1)) AS repos,
                       COUNT(DISTINCT split_part(s.reference, '#', 1)) FILTER (WHERE (s.payload->>'fork')::boolean IS TRUE) AS forks
                FROM module m JOIN module_source s ON s.module_id = m.id AND s.type = 'github' LEFT JOIN editor e ON e.id = m.editor_id
                WHERE NOT m.core AND (m.test_flag IS NULL OR m.test_flag = 'admin:real')
                GROUP BY m.id, m.module_key, m.name, e.name HAVING COUNT(*) > 1
                ORDER BY repos DESC, forks DESC, m.name LIMIT 10
                SQL),
        ];
        $panels = [];
        foreach ($shown as $key) {
            $panels[$key] = $cache->get('panel.v2.'.$key.'.'.$v, $queries[$key]);
        }

        // logos of the main editors, avatars of the main contributors (RM3958)
        $showcase = $cache->get('showcase.'.$stamps->key(['editor', 'person', 'module', 'module_contribution']), static fn () => [
            'editors' => $db->fetchAllAssociative("SELECT e.slug, e.name, e.logo, COUNT(m.id) AS n FROM editor e JOIN module m ON m.editor_id = e.id AND NOT m.core AND NOT m.fork_only AND (m.test_flag IS NULL OR m.test_flag = 'admin:real') WHERE e.logo IS NOT NULL GROUP BY e.id ORDER BY n DESC, e.name LIMIT 30"),
            'people' => $db->fetchAllAssociative('SELECT p.id, p.name, p.login, p.avatar, COUNT(DISTINCT c.module_id) AS modules, SUM(c.commits) AS commits FROM person p JOIN person a ON a.id = p.id OR a.owner_id = p.id JOIN module_contribution c ON c.person_id = a.id WHERE p.avatar IS NOT NULL AND p.owner_id IS NULL GROUP BY p.id ORDER BY modules DESC, commits DESC LIMIT 90'),
        ]);
        return $this->render('home/index.html.twig', ['figures' => $figures, 'panels' => $panels, 'showcase' => $showcase, 'titles' => array_map(static fn ($p) => $p[0], Preferences::PANELS)]);
    }

    /** The names the Dolibear pulls out of the blocks (loaded by assets/modules/dolibear.js, not in the page). */
    #[Route('/dolibear.json', name: 'home_bear_words', methods: ['GET'])]
    public function bear(Connection $db, #[Target('cache.dashboard')] CacheInterface $cache, \App\Cache\Stamps $stamps): JsonResponse
    {
        $response = new JsonResponse($this->bearWords($db, $cache, $stamps));
        $response->setPublic()->setMaxAge(300); // a new draw every 5 minutes is plenty

        return $response;
    }

    /**
     * What the Dolibear pulls out of the blocks of the dashboard with his magic wand: a few names
     * drawn at random in the catalogue, one list per block (each name links to its page).
     *
     * @return array<string, list<array{0: string, 1: string}>> block => [[name, url], …]
     */
    private function bearWords(Connection $db, CacheInterface $cache, \App\Cache\Stamps $stamps): array
    {
        // a pool of names kept with the figures, 30 drawn from it at each visit
        $pool = $cache->get('bear_words.'.$stamps->key(['module', 'editor', 'person', 'feature', 'core_proposal']), fn () => $this->bearPool($db));

        return array_map(static function (array $names) {
            shuffle($names);

            return array_slice($names, 0, 30);
        }, $pool);
    }

    /** @return array<string, list<array{0: string, 1: string}>> */
    private function bearPool(Connection $db): array
    {
        $pick = static fn (string $sql) => $db->fetchAllNumeric($sql);
        $url = fn (string $route, array $params) => $this->generateUrl($route, $params);
        $real = "NOT core AND NOT fork_only AND (test_flag IS NULL OR test_flag = 'admin:real')";

        return [
            'modules' => array_map(static fn ($r) => [$r[0], $url('module_show', ['key' => $r[1]])], $pick("SELECT name, module_key FROM module WHERE $real AND name <> '' ORDER BY random() LIMIT 200")),
            'editors' => array_map(static fn ($r) => [$r[0], $url('editor_show', ['slug' => $r[1]])], $pick("SELECT e.name, e.slug FROM editor e WHERE EXISTS (SELECT 1 FROM module m WHERE m.editor_id = e.id AND $real) ORDER BY random() LIMIT 200")),
            'people' => array_map(static fn ($r) => [$r[0], $url('person_show', ['id' => $r[1]])], $pick("SELECT COALESCE(NULLIF(name, ''), login), id FROM person WHERE owner_id IS NULL AND COALESCE(NULLIF(name, ''), login) IS NOT NULL ORDER BY random() LIMIT 200")),
            'features' => array_map(static fn ($r) => [$r[0], $url('feature_show', ['ref' => $r[1]])], $pick("SELECT label_fr, ref FROM feature WHERE origin <> 'grouped' AND label_fr <> '' ORDER BY random() LIMIT 200")),
            'proposals' => array_map(static fn ($r) => [$r[0], $url('core_proposal_show', ['number' => $r[1]])], $pick("SELECT title, number FROM core_proposal WHERE title <> '' ORDER BY random() LIMIT 200")),
        ];
    }
}
