<?php

namespace App\Controller;

use App\Community\ModuleIdParser;
use App\Community\PartnerParser;
use App\Entity\ModuleIdRange;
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

    #[Route('/partenaires', name: 'community_partners')]
    public function partners(\App\Forge\ForgeConfig $forgeConfig): Response
    {
        $partners = $this->em->createQuery('SELECT p, e FROM '.Partner::class.' p LEFT JOIN p.editor e ORDER BY p.country, p.name')->getResult();
        $modules = [];
        foreach ($this->db->fetchAllAssociative("SELECT editor_id, COUNT(*) AS n FROM module WHERE editor_id IS NOT NULL AND NOT core AND NOT fork_only AND (test_flag IS NULL OR test_flag = 'admin:real') GROUP BY editor_id") as $r) {
            $modules[$r['editor_id']] = (int) $r['n'];
        }

        return $this->render('community/partners.html.twig', ['partners' => $partners, 'modules' => $modules, 'forges' => $forgeConfig->all(), 'source' => PartnerParser::URL]);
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
        $ranges = $qb->getQuery()->getResult();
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
            ORDER BY COUNT(*) DESC, m.numero LIMIT 100
            SQL);

        return $this->render('community/numbers.html.twig', ['ranges' => $ranges, 'used' => $used, 'shared' => $shared, 'q' => $q, 'source' => ModuleIdParser::URL]);
    }

    #[Route('/forges', name: 'community_forges')]
    public function forges(\App\Forge\ForgeConfig $config): Response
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

        return $this->render('community/forges.html.twig', ['forges' => $forges, 'stats' => $stats, 'owners' => $owners, 'discovered' => $discovered]);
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
