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
        private readonly \App\Repository\ReviewRepository $reviews,
        private readonly \Doctrine\ORM\EntityManagerInterface $em,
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
            'score' => 'e.qualityScore',
        ], 'modules', 'desc');
        $pager = Pagination::fromRequest($request)->callback(
            $this->editors->countRanked($state),
            fn (int $offset, int $limit) => $this->editors->ranked($offset, $limit, $state),
        );

        return $this->render('editor/index.html.twig', ['pager' => $pager, 'state' => $state, 'countries' => $this->editors->countries()]);
    }

    #[Route('/editors/{slug}', name: 'editor_show', requirements: ['slug' => '[a-z0-9-]+'])]
    public function show(string $slug, Request $request, \App\Forge\ForgeConfig $forges): Response
    {
        $editor = $this->editors->findOneBySlug($slug) ?? throw $this->createNotFoundException();
        $qb = $this->modules->searchQuery(null, null, false, null, $editor->getSlug())
            ->leftJoin('m.releases', 'r')->addSelect('r')
            ->leftJoin('m.sources', 's')->addSelect('s');

        return $this->render('editor/show.html.twig', [
            'editor' => $editor,
            'stats' => $this->editors->stats($editor),
            'forges' => $forges->ofEditor($editor->getSlug()),
            'partner' => $this->em->getRepository(\App\Entity\Partner::class)->findOneBy(['editor' => $editor]),
            'id_ranges' => $this->em->getRepository(\App\Entity\ModuleIdRange::class)->findBy(['editor' => $editor], ['start' => 'ASC']),
            'contributors' => $this->people->forEditor($editor),
            'forks' => $this->editors->forks($editor),
            'pager' => Pagination::fromRequest($request)->query($qb, true),
            'reviews' => $this->reviews->forTarget($editor),
            'review_summary' => $this->reviews->summary($editor),
            'my_review' => $this->getUser() instanceof \App\Entity\User ? $this->reviews->findOneFor($this->getUser(), $editor) : null,
            'can_review' => ReviewController::canReview($this->getUser() instanceof \App\Entity\User ? $this->getUser() : null),
            'tokens' => $this->isGranted('ROLE_ADMIN') ? $this->em->getRepository(\App\Entity\EditorApiToken::class)->findBy(['editor' => $editor], ['createdAt' => 'DESC']) : [],
            'new_token' => $request->getSession()->getFlashBag()->get('api_token')[0] ?? null,
        ]);
    }
}
