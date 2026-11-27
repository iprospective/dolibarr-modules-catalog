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
    public function __construct(private readonly ModuleRepository $modules)
    {
    }

    #[Route('/', name: 'home')]
    public function home(): Response
    {
        return $this->redirectToRoute('module_index');
    }

    #[Route('/modules', name: 'module_index')]
    public function index(Request $request): Response
    {
        $query = $request->query->getString('q');
        $family = $request->query->getString('family');
        $category = $request->query->getString('category');
        $editor = $request->query->getString('editor');
        $scope = $request->query->getString('scope', 'external');
        $core = match ($scope) {
            'core' => true,
            'all' => null,
            default => false,
        };

        $source = $request->query->getString('source');
        $qb = $this->modules->searchQuery($query, $family, $core, $category, $editor, $source)
            ->leftJoin('m.releases', 'r')->addSelect('r')
            ->leftJoin('m.sources', 's')->addSelect('s');
        $pager = Pagination::fromRequest($request)->query($qb, true);

        return $this->render('module/index.html.twig', [
            'pager' => $pager,
            'families' => $this->modules->families(),
            'categories' => $this->modules->categories(),
            'category' => $category,
            'editor' => $editor,
            'source' => $source,
            'q' => $query,
            'family' => $family,
            'scope' => $scope,
        ]);
    }

    #[Route('/editors', name: 'editor_index')]
    public function editors(Request $request): Response
    {
        $pager = Pagination::fromRequest($request)->callback(
            $this->modules->countEditors(),
            fn (int $offset, int $limit) => $this->modules->editors($offset, $limit),
        );

        return $this->render('module/editors.html.twig', ['pager' => $pager]);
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
    public function show(string $key): Response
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
        ]);
    }
}
