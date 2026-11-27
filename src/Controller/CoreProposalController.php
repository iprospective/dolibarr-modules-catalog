<?php

namespace App\Controller;

use App\Pagination\Pagination;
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
        $query = $request->query->getString('q');
        $state = $request->query->getString('state');
        $featuresOnly = '0' !== $request->query->getString('features', '1');

        return $this->render('core_proposal/index.html.twig', [
            'pager' => Pagination::fromRequest($request)->query($proposals->searchQuery($query, $state, $featuresOnly)),
            'q' => $query,
            'state' => $state,
            'featuresOnly' => $featuresOnly,
        ]);
    }
}
