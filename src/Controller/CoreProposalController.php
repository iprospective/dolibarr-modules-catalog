<?php

namespace App\Controller;

use App\Entity\CoreProposal;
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
        $kind = $request->query->getString('kind', CoreProposal::KIND_PR);
        $featuresOnly = '0' !== $request->query->getString('features', '1');
        $linkedOnly = '1' === $request->query->getString('linked');
        $pager = Pagination::fromRequest($request)->query($proposals->searchQuery($query, $state, $featuresOnly, $kind, $linkedOnly));

        return $this->render('core_proposal/index.html.twig', [
            'pager' => $pager,
            'links' => $proposals->featureLinks($pager->items),
            'q' => $query,
            'state' => $state,
            'kind' => $kind,
            'featuresOnly' => $featuresOnly,
            'linkedOnly' => $linkedOnly,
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
