<?php

namespace App\Controller;

use App\Entity\CoreProposal;
use App\Pagination\Pagination;
use App\Pagination\TableState;
use App\Repository\CoreProposalRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class CoreProposalController extends AbstractController
{
    #[Route('/core-proposals', name: 'core_proposal_index')]
    public function index(Request $request, CoreProposalRepository $proposals): Response
    {
        $state = TableState::fromRequest($request, [
            'number' => 'p.number',
            'title' => 'p.title',
            'nature' => 'p.kind',
            'author' => 'p.authorLogin',
            'thumbs' => 'p.thumbsUp',
            'created' => 'p.createdAt',
        ], 'created', 'desc');
        $pager = Pagination::fromRequest($request)->query($proposals->listQuery($state));

        return $this->render('core_proposal/index.html.twig', [
            'pager' => $pager,
            'state' => $state,
            'links' => $proposals->featureLinks($pager->items),
            'natures' => CoreProposalRepository::NATURES,
            'years' => array_combine($y = range((int) date('Y'), 2011), $y),
        ]);
    }

    #[Route('/core/{number}', name: 'core_proposal_show', requirements: ['number' => '\\d+'])]
    public function show(int $number, CoreProposalRepository $proposals): Response
    {
        $item = $proposals->findOneBy(['repository' => 'Dolibarr/dolibarr', 'number' => $number]) ?? throw $this->createNotFoundException();

        return $this->render('core_proposal/show.html.twig', [
            'item' => $item,
            'links' => $proposals->featureLinks([$item])[$item->getId()] ?? [],
            'cited' => $proposals->byNumbers($item->getRefs()),
            'citing' => $proposals->citing($item),
        ]);
    }
}
