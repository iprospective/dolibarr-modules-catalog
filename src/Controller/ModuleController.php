<?php

namespace App\Controller;

use App\Enum\DependencyType;
use App\Pagination\Pagination;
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
    public function index(Request $request, \App\ListView\ModuleList $list): Response
    {
        $query = $request->query->getString('q');
        $editor = $request->query->getString('editor'); // editor slug (links from the editor pages)
        $scope = $request->query->getString('scope', 'external');
        $state = $list->state($request);
        $pager = Pagination::fromRequest($request)->query($list->query($state, $scope, $query, '' !== $editor ? $editor : null), true);

        return $this->render('module/index.html.twig', [
            'pager' => $pager,
            'state' => $state,
            'columns' => $list->columns(),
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
