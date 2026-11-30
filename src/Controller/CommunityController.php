<?php

namespace App\Controller;

use App\Community\ModuleIdParser;
use App\Community\PartnerParser;
use App\Entity\ModuleIdRange;
use App\ListView\ArrayList;
use App\ListView\Column;
use App\Entity\Partner;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Yaml\Yaml;

/** Community pages (RM3942): Preferred Partners, reserved module numbers, sources of the tool. */
final class CommunityController extends AbstractController
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Connection $db)
    {
    }

    /** The DevCamps of Dolibarr and the editors and contributors who were there (RM4007). */
    #[Route('/devcamps', name: 'community_devcamps')]
    public function devcamps(): Response
    {
        $camps = $this->db->fetchAllAssociative('SELECT id, slug, name, year, starts_on, wiki_title FROM devcamp ORDER BY year DESC, starts_on DESC NULLS LAST, name');
        $editors = $people = [];
        foreach ($this->db->fetchAllAssociative('SELECT x.devcamp_id, e.slug, e.name FROM devcamp_editor x JOIN editor e ON e.id = x.editor_id ORDER BY e.name') as $r) {
            $editors[$r['devcamp_id']][] = $r;
        }
        foreach ($this->db->fetchAllAssociative('SELECT x.devcamp_id, p.id, p.name FROM devcamp_person x JOIN person p ON p.id = x.person_id ORDER BY p.name') as $r) {
            $people[$r['devcamp_id']][] = $r;
        }

        return $this->render('community/devcamps.html.twig', ['camps' => $camps, 'editors' => $editors, 'people' => $people]);
    }

    #[Route('/partenaires', name: 'community_partners')]
    public function partners(\App\Forge\ForgeConfig $forgeConfig, Request $request): Response
    {
        $partners = $this->em->createQuery('SELECT p, e FROM '.Partner::class.' p LEFT JOIN p.editor e ORDER BY p.country, p.name')->getResult();
        $modules = [];
        foreach ($this->db->fetchAllAssociative("SELECT editor_id, COUNT(*) AS n FROM module WHERE editor_id IS NOT NULL AND NOT core AND NOT fork_only AND (test_flag IS NULL OR test_flag = 'admin:real') GROUP BY editor_id") as $r) {
            $modules[$r['editor_id']] = (int) $r['n'];
        }

        $countries = array_values(array_unique(array_filter(array_map(static fn (Partner $p) => $p->getCountry(), $partners))));
        sort($countries);
        $services = array_values(array_unique(array_merge(...array_map(static fn (Partner $p) => $p->getServices(), $partners), ...[[]])));
        $list = ArrayList::build($request, null, $partners, [
            'name' => static fn (Partner $p) => $p->getName(),
            'country' => static fn (Partner $p) => [$p->getCountry()],
            'website' => static fn (Partner $p) => $p->getWebsite(),
            'services' => static fn (Partner $p) => $p->getServices(),
            'editor' => static fn (Partner $p) => null !== $p->getEditor() ? 'yes' : 'no',
            'modules' => static fn (Partner $p) => null !== $p->getEditor() ? ($modules[$p->getEditor()->getId()] ?? 0) : null,
            'score' => static fn (Partner $p) => $p->getEditor()?->getQualityScore(),
            'activity' => static fn (Partner $p) => [$p->getEditor()?->getActivity()],
        ], 'country', 'asc', 100) + ['columns' => [
            new Column('name', 'Partenaire', true, Column::text('name', 'nom…')),
            new Column('country', 'Pays', true, Column::select('country', array_combine($countries, $countries))),
            new Column('website', 'Site', true, Column::text('website', 'site…')),
            new Column('services', 'Services', false, Column::select('services', array_combine($services, $services))),
            new Column('editor', 'Éditeur dans le catalogue', true, Column::select('editor', ['yes' => 'avec des modules', 'no' => 'aucun module connu'])),
            new Column('modules', 'Modules', true, null, 'num'),
            new Column('score', 'Note', true, null, 'num'),
            new Column('activity', 'Activité', false, Column::select('activity', array_map(static fn ($d) => $d[0], \App\Quality\Activity::ACTOR)), '', true),
        ]];

        return $this->render('community/partners.html.twig', ['list' => $list, 'total' => \count($partners), 'modules' => $modules, 'forges' => $forgeConfig->all(), 'source' => PartnerParser::URL]);
    }

    #[Route('/numeros', name: 'community_numbers')]
    public function numbers(Request $request): Response
    {
        $q = trim($request->query->getString('q'));
        $qb = $this->em->createQueryBuilder()->select('r', 'e')->from(ModuleIdRange::class, 'r')->leftJoin('r.editor', 'e')->orderBy('r.start');
        if ('' !== $q) {
            if (ctype_digit($q)) {
                $qb->where('r.start <= :n AND r.end >= :n')->setParameter('n', (int) $q);
            } else {
                $qb->where('LOWER(r.owner) LIKE :q OR LOWER(e.name) LIKE :q')->setParameter('q', '%'.mb_strtolower($q).'%');
            }
        }
        $all = $qb->getQuery()->getResult();
        // catalogued modules per range
        $used = [];
        foreach ($this->db->fetchAllAssociative(<<<'SQL'
            SELECT r.id, COUNT(m.id) AS n FROM module_id_range r
            JOIN module m ON m.numero BETWEEN r.start_id AND r.end_id AND NOT m.core AND (m.test_flag IS NULL OR m.test_flag = 'admin:real')
            GROUP BY r.id
            SQL) as $r) {
            $used[$r['id']] = (int) $r['n'];
        }
        // numbers declared by several modules of different editors
        $shared = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT m.numero, COUNT(*) AS n, string_agg(m.name || ' (' || COALESCE(e.name, '?') || ')', ' · ' ORDER BY m.name) AS modules
            FROM module m LEFT JOIN editor e ON e.id = m.editor_id
            WHERE m.numero IS NOT NULL AND NOT m.core AND NOT m.fork_only AND (m.test_flag IS NULL OR m.test_flag = 'admin:real')
            GROUP BY m.numero HAVING COUNT(DISTINCT COALESCE(m.editor_id, -m.id)) > 1
            ORDER BY COUNT(*) DESC, m.numero
            SQL);

        $ranges = ArrayList::build($request, null, $all, [
            'start' => static fn (ModuleIdRange $r) => $r->getStart(),
            'end' => static fn (ModuleIdRange $r) => $r->getEnd(),
            'owner' => static fn (ModuleIdRange $r) => $r->isFree() ? 'libre' : $r->getOwner(),
            'country' => static fn (ModuleIdRange $r) => $r->getCountry(),
            'editor' => static fn (ModuleIdRange $r) => $r->getEditor()?->getName(),
            'used' => static fn (ModuleIdRange $r) => $used[$r->getId()] ?? 0,
            'size' => static fn (ModuleIdRange $r) => $r->getSize(),
            'kind' => static fn (ModuleIdRange $r) => [$r->isFree() ? 'free' : (null !== $r->getEditor() ? 'linked' : 'reserved')],
        ], 'start', 'asc', 100) + ['columns' => [
            new Column('start', 'De', true, null, 'num'),
            new Column('end', 'À', true, null, 'num'),
            new Column('owner', 'Réservée par', true, Column::text('owner', 'éditeur…')),
            new Column('country', 'Pays', true, Column::text('country', 'pays…')),
            new Column('editor', 'Éditeur dans le catalogue', true, Column::select('kind', ['linked' => 'rattachée', 'reserved' => 'non rattachée', 'free' => 'libre'])),
            new Column('used', 'Modules catalogués', true, null, 'num'),
            new Column('size', 'Taille', true, null, 'num', true),
            new Column('raw', 'Ligne du wiki', false, null, 'small', true),
        ]];
        $sharedList = ArrayList::build($request, 'shared', $shared, [
            'numero' => static fn ($r) => (int) $r['numero'],
            'n' => static fn ($r) => (int) $r['n'],
            'modules' => static fn ($r) => $r['modules'],
        ], 'n', 'desc') + ['columns' => [
            new Column('numero', 'Numéro', true, null, 'num'),
            new Column('n', 'Modules', true, null, 'num'),
            new Column('modules', 'Lesquels', true, Column::text('modules', 'module ou éditeur…')),
        ]];

        return $this->render('community/numbers.html.twig', ['ranges' => $ranges, 'shared' => $sharedList, 'used' => $used, 'q' => $q, 'source' => ModuleIdParser::URL]);
    }

    #[Route('/forges', name: 'community_forges')]
    public function forges(\App\Forge\ForgeConfig $config, Request $request): Response
    {
        $stats = [];
        foreach ($this->db->fetchAllAssociative(<<<'SQL'
            SELECT CASE WHEN s.type = 'github' THEN 'github' ELSE s.payload->>'forge' END AS forge,
                   COUNT(DISTINCT s.module_id) FILTER (WHERE (s.payload->>'fork')::boolean IS NOT TRUE) AS modules,
                   COUNT(*) FILTER (WHERE (s.payload->>'fork')::boolean IS TRUE) AS forks,
                   COUNT(DISTINCT LOWER(s.payload->>'owner')) AS owners,
                   MAX(s.payload->>'pushed_at') AS last_push
            FROM module_source s WHERE s.type IN ('github', 'forge') GROUP BY 1
            SQL) as $r) {
            $stats[$r['forge']] = $r;
        }
        $forges = ['github' => ['type' => 'github', 'name' => 'GitHub', 'url' => 'https://github.com']] + $config->all();
        $slugs = array_values(array_filter(array_column($forges, 'editor')));
        $owners = [];
        foreach ([] === $slugs ? [] : $this->em->getRepository(\App\Entity\Editor::class)->findBy(['slug' => $slugs]) as $e) {
            $owners[$e->getSlug()] = $e;
        }
        // forges discovered through Packagist (a package whose repository is elsewhere)
        $discovered = $this->db->fetchAllAssociative("SELECT payload->>'forge_name' AS name, COUNT(DISTINCT module_id) AS modules FROM module_source WHERE type = 'forge' AND payload->>'forge' = 'packagist' GROUP BY 1 ORDER BY 2 DESC");

        $rows = [];
        foreach ($forges as $key => $f) {
            $rows[] = $f + ['key' => $key, 'stats' => $stats[$key] ?? null, 'owner' => isset($f['editor']) ? ($owners[$f['editor']] ?? null) : null];
        }
        $types = ['github' => 'GitHub', 'gitlab' => 'GitLab', 'gitea' => 'Gitea / Forgejo', 'gogs' => 'Gogs', 'sourceforge' => 'SourceForge', 'packagist' => 'Packagist (découverte)'];
        $list = ArrayList::build($request, null, $rows, [
            'name' => static fn ($f) => $f['name'],
            'type' => static fn ($f) => [$f['type']],
            'mode' => static fn ($f) => [!empty($f['all']) ? 'all' : (!empty($f['groups']) ? 'groups' : 'search')],
            'editor' => static fn ($f) => $f['owner']?->getName(),
            'modules' => static fn ($f) => (int) ($f['stats']['modules'] ?? 0),
            'forks' => static fn ($f) => (int) ($f['stats']['forks'] ?? 0),
            'owners' => static fn ($f) => (int) ($f['stats']['owners'] ?? 0),
            'last' => static fn ($f) => $f['stats']['last_push'] ?? null,
        ], 'modules', 'desc') + ['columns' => [
            new Column('name', 'Forge', true, Column::text('name', 'forge…')),
            new Column('type', 'Type', true, Column::select('type', $types)),
            new Column('mode', 'Lecture', false, Column::select('mode', ['search' => 'recherche', 'all' => 'tous les projets', 'groups' => 'groupes d\'un éditeur'])),
            new Column('editor', 'Éditeur', true, Column::text('editor', 'éditeur…')),
            new Column('modules', 'Modules', true, null, 'num'),
            new Column('forks', 'Forks', true, null, 'num'),
            new Column('owners', 'Comptes', true, null, 'num'),
            new Column('last', 'Dernière activité', true, null, 'nowrap'),
            new Column('url', 'Adresse', false, null, '', true),
        ]];
        $discoveredList = ArrayList::build($request, 'discovered', $discovered, [
            'name' => static fn ($d) => $d['name'],
            'modules' => static fn ($d) => (int) $d['modules'],
        ], 'modules', 'desc') + ['columns' => [
            new Column('name', 'Hôte', true, Column::text('name', 'hôte…')),
            new Column('modules', 'Modules', true, null, 'num'),
        ]];

        return $this->render('community/forges.html.twig', ['list' => $list, 'discovered' => $discoveredList, 'types' => $types]);
    }

    #[Route('/sources', name: 'community_sources')]
    public function sources(#[Autowire('%kernel.project_dir%/config/catalog')] string $dir): Response
    {
        $groups = Yaml::parseFile($dir.'/sources.yaml')['groups'] ?? [];
        $forges = Yaml::parseFile($dir.'/forges.yaml')['forges'] ?? [];
        $slugs = array_filter(array_column($forges, 'editor'));
        $owners = [] === $slugs ? [] : $this->em->getRepository(\App\Entity\Editor::class)->findBy(['slug' => array_values($slugs)]);
        foreach ($forges as &$f) {
            foreach ($owners as $e) {
                if ($e->getSlug() === ($f['editor'] ?? null)) {
                    $f['owner'] = $e;
                }
            }
        }
        unset($f);
        foreach ($groups as &$group) {
            foreach ($group['sources'] as &$source) {
                $source['n'] = null;
                if (isset($source['count'])) {
                    try {
                        $source['n'] = (int) $this->db->fetchOne($source['count']);
                    } catch (\Throwable) {
                        // a table not created yet: no figure
                    }
                }
            }
        }
        unset($group, $source);

        return $this->render('community/sources.html.twig', ['groups' => $groups, 'forges' => $forges]);
    }
}
