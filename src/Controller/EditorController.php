<?php

namespace App\Controller;

use App\Pagination\Pagination;
use App\Pagination\TableState;
use App\Repository\EditorRepository;
use App\Repository\ModuleRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class EditorController extends AbstractController
{
    public function __construct(
        private readonly EditorRepository $editors,
        private readonly ModuleRepository $modules,
        private readonly \App\Repository\PersonRepository $people,
    ) {
    }

    #[Route('/editors', name: 'editor_index')]
    public function index(Request $request): Response
    {
        $state = TableState::fromRequest($request, [
            'name' => 'e.name',
            'country' => 'e.country',
            'modules' => 'n',
            'categories' => 'categories',
        ], 'modules', 'desc');
        $pager = Pagination::fromRequest($request)->callback(
            $this->editors->countRanked($state),
            fn (int $offset, int $limit) => $this->editors->ranked($offset, $limit, $state),
        );

        return $this->render('editor/index.html.twig', ['pager' => $pager, 'state' => $state, 'countries' => $this->editors->countries()]);
    }

    #[Route('/editors/{slug}', name: 'editor_show', requirements: ['slug' => '[a-z0-9-]+'])]
    public function show(string $slug, Request $request): Response
    {
        $editor = $this->editors->findOneBySlug($slug) ?? throw $this->createNotFoundException();
        $qb = $this->modules->searchQuery(null, null, false, null, $editor->getSlug())
            ->leftJoin('m.releases', 'r')->addSelect('r')
            ->leftJoin('m.sources', 's')->addSelect('s');

        return $this->render('editor/show.html.twig', [
            'editor' => $editor,
            'stats' => $this->editors->stats($editor),
            'contributors' => $this->people->forEditor($editor),
            'forks' => $this->editors->forks($editor),
            'pager' => Pagination::fromRequest($request)->query($qb, true),
        ]);
    }
}
