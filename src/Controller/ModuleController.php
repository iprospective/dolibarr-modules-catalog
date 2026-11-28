<?php

namespace App\Controller;

use App\Enum\DependencyType;
use App\Pagination\Pagination;
use App\Pagination\TableState;
use App\Repository\ModuleRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ModuleController extends AbstractController
{
    public function __construct(
        private readonly ModuleRepository $modules,
        private readonly \App\Repository\ReviewRepository $reviews,
        private readonly \App\Quality\QualityScorer $scorer,
        private readonly \Doctrine\DBAL\Connection $db,
    ) {
    }

    #[Route('/modules', name: 'module_index')]
    public function index(Request $request): Response
    {
        $query = $request->query->getString('q');
        $editor = $request->query->getString('editor'); // editor slug (links from the editor pages)
        $scope = $request->query->getString('scope', 'external');
        $core = match ($scope) {
            'core' => true,
            'all' => null,
            default => false, // external, tests
        };
        $state = TableState::fromRequest($request, [
            'name' => 'm.name',
            'numero' => 'm.numero',
            'editor' => 'm.editorName',
            'category' => 'm.category',
            'price' => 'm.priceEur',
            'deps' => 'SIZE(m.dependencies)',
            'features' => 'SIZE(m.coverages)',
            'repos' => 'repoCount',
            'quality' => 'qualitySort',
            'rating' => 'ratingSort',
            'editor_score' => 'editorScoreSort',
            'seen' => 'm.lastSeenAt',
        ], 'name');

        $qb = $this->modules->searchQuery($query, null, $core, $state->filter('category'), '' !== $editor ? $editor : null, $state->filter('source'))
            ->leftJoin('m.releases', 'r')->addSelect('r')
            ->leftJoin('m.sources', 's')->addSelect('s')
            // repositories publishing the module (GitHub copies and forks): the most forked first
            ->addSelect("(SELECT COUNT(rc.id) FROM App\\Entity\\ModuleSource rc WHERE rc.module = m AND rc.type = 'github') AS HIDDEN repoCount")
            ->addSelect('COALESCE(m.qualityScore, -1) AS HIDDEN qualitySort', 'COALESCE(m.ratingAvg, 0) AS HIDDEN ratingSort')
            // the score of the editor (RM3941), shown and sortable in the list
            ->leftJoin('m.editor', 'me')->addSelect('me')
            ->addSelect('COALESCE(me.qualityScore, -1) AS HIDDEN editorScoreSort');
        // test and template modules (myModule, Test…) are listed apart
        match ($scope) {
            'tests' => $qb->andWhere("m.testFlag IS NOT NULL AND m.testFlag <> 'admin:real'"),
            'external' => $qb->andWhere("m.testFlag IS NULL OR m.testFlag = 'admin:real'"),
            default => null,
        };
        if (null !== $v = $state->filter('quality')) {
            // "75" = at least 75
            if (ctype_digit($v)) {
                $qb->andWhere('m.qualityScore >= :fquality')->setParameter('fquality', (int) $v);
            }
        }
        if (null !== $v = $state->filter('lifecycle')) {
            $qb->andWhere('m.lifecycle = :flifecycle')->setParameter('flifecycle', $v);
        }
        match ($state->filter('rating')) {
            'yes' => $qb->andWhere('m.ratingCount > 0'),
            '4' => $qb->andWhere('m.ratingAvg >= 4'),
            default => null,
        };
        if (null !== $v = $state->like('name')) {
            $qb->andWhere('LOWER(m.name) LIKE :fname OR LOWER(m.moduleKey) LIKE :fname')->setParameter('fname', $v);
        }
        if (null !== $v = $state->filter('numero')) {
            // "none" = no number; "500000-599999" = a range; "104000" = exactly
            if ('none' === $v) {
                $qb->andWhere('m.numero IS NULL');
            } elseif (preg_match('/^(\d+)\s*-\s*(\d+)$/', $v, $nm)) {
                $qb->andWhere('m.numero BETWEEN :fnum1 AND :fnum2')->setParameter('fnum1', (int) $nm[1])->setParameter('fnum2', (int) $nm[2]);
            } elseif (ctype_digit($v)) {
                $qb->andWhere('m.numero = :fnum')->setParameter('fnum', (int) $v);
            }
        }
        if (null !== $v = $state->like('editor')) {
            $qb->andWhere('LOWER(m.editorName) LIKE :feditor')->setParameter('feditor', $v);
        }
        match ($state->filter('price')) {
            'free' => $qb->andWhere('m.priceEur = 0'),
            'paid' => $qb->andWhere('m.priceEur > 0'),
            'unknown' => $qb->andWhere('m.priceEur IS NULL'),
            default => null,
        };
        if (null !== $v = $state->like('version')) {
            $qb->andWhere('EXISTS (SELECT 1 FROM App\\Entity\\ModuleRelease rv WHERE rv.module = m AND LOWER(rv.version) LIKE :fversion)')->setParameter('fversion', $v);
        }
        if (null !== $v = $state->filter('dolibarr')) {
            // modules declaring a compatibility range that contains this major version
            $major = (int) $v;
            $qb->andWhere('EXISTS (SELECT 1 FROM App\\Entity\\ModuleRelease rd WHERE rd.module = m AND rd.dolibarrMin IS NOT NULL AND CAST(SUBSTRING(rd.dolibarrMin, 1, LOCATE(\'.\', rd.dolibarrMin) - 1) AS INTEGER) <= :fmajor AND (rd.dolibarrMax IS NULL OR CAST(SUBSTRING(rd.dolibarrMax, 1, LOCATE(\'.\', rd.dolibarrMax) - 1) AS INTEGER) >= :fmajor))')->setParameter('fmajor', $major);
        }
        match ($state->filter('features')) {
            'yes' => $qb->andWhere('SIZE(m.coverages) > 0'),
            'no' => $qb->andWhere('SIZE(m.coverages) = 0'),
            default => null,
        };
        $state->applySort($qb, 'm.id');
        $pager = Pagination::fromRequest($request)->query($qb, true);

        return $this->render('module/index.html.twig', [
            'pager' => $pager,
            'state' => $state,
            'categories' => $this->modules->categories(),
            'editor' => $editor,
            'q' => $query,
            'scope' => $scope,
        ]);
    }

    #[Route('/modules/graph', name: 'module_graph')]
    public function graph(Request $request): Response
    {
        $includeCore = $request->query->getBoolean('core');
        $edges = $this->modules->allDependsEdges();
        $targets = $this->modules->indexByKeys(array_map(static fn ($d) => $d->getTargetKey(), $edges));

        $lines = [];
        foreach ($edges as $edge) {
            $target = $targets[$edge->getTargetKey()] ?? null;
            if (!$includeCore && null !== $target && $target->isCore()) {
                continue;
            }
            $lines[] = [
                'from' => $edge->getModule(),
                'toKey' => $edge->getTargetKey(),
                'to' => $target,
            ];
        }

        return $this->render('module/graph.html.twig', ['pager' => Pagination::fromRequest($request)->array($lines), 'includeCore' => $includeCore]);
    }

    #[Route('/modules/{key}', name: 'module_show', requirements: ['key' => '[a-z0-9_-]+'])]
    public function show(string $key, \App\Quality\LifecycleResolver $lifecycle, \App\Community\ModuleNumbering $numbering): Response
    {
        $module = $this->modules->findOneByKey($key) ?? throw $this->createNotFoundException();

        $outgoing = [];
        foreach (DependencyType::cases() as $type) {
            $deps = $module->getDependenciesOfType($type);
            $outgoing[$type->value] = [
                'label' => $type->label(),
                'items' => $deps,
            ];
        }
        $known = $this->modules->indexByKeys(array_map(static fn ($d) => $d->getTargetKey(), $module->getDependencies()->toArray()));

        return $this->render('module/show.html.twig', [
            'module' => $module,
            'outgoing' => $outgoing,
            'known' => $known,
            'dependents' => $this->modules->findIncoming($key, DependencyType::Depends),
            'conflictsIncoming' => $this->modules->findIncoming($key, DependencyType::ConflictWith),
            'similar' => $this->modules->similarTo($module),
            'quality' => $this->scorer->score($module),
            'numbering' => $numbering->describe($module),
            'replaces' => $this->modules->findBy(['replacedBy' => $module], ['name' => 'ASC']),
            'lifecycle_hints' => $this->isGranted('ROLE_ADMIN') ? $lifecycle->hints($module) : [],
            'usage_range' => $this->publicUsageRange($module),
            'reviews' => $this->reviews->forTarget($module),
            'review_summary' => $this->reviews->summary($module),
            'my_review' => $this->getUser() instanceof \App\Entity\User ? $this->reviews->findOneFor($this->getUser(), $module) : null,
            'can_review' => ReviewController::canReview($this->getUser() instanceof \App\Entity\User ? $this->getUser() : null),
        ]);
    }

    /** The usage figures of the editor are shown only as a range, and only when he chose it. */
    private function publicUsageRange(\App\Entity\Module $module): ?string
    {
        $public = $this->db->fetchOne("SELECT 1 FROM module_stat WHERE module_id = ? AND visibility = 'range' LIMIT 1", [$module->getId()]);

        return $public ? \App\Quality\QualityScorer::range($this->scorer->usage12($module)) : null;
    }
}
