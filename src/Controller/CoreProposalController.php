<?php

namespace App\Controller;

use App\ListView\ArrayList;
use App\ListView\Column;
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

        $years = array_map('strval', range((int) date('Y'), 2011));
        $columns = [
            new Column('number', '#', true),
            new Column('title', 'Titre', true, Column::text('title', 'titre…')),
            new Column('nature', 'Nature', true, Column::select('nature', CoreProposalRepository::NATURES)),
            new Column('type', 'Type', false, Column::select('type', ['feature' => 'nouveauté / demande', 'fix' => 'correction, autre'])),
            new Column('features', 'Fonctionnalités', false, Column::select('linked', ['yes' => 'reliés', 'no' => 'non reliés'])),
            new Column('author', 'Auteur', true, Column::text('author', 'pseudo…')),
            new Column('thumbs', '👍', true, Column::select('thumbs', ['1' => '1 ou plus', '5' => '5 ou plus', '10' => '10 ou plus']), 'num'),
            new Column('created', 'Créé', true, Column::select('year', array_combine($years, $years)), 'nowrap'),
            new Column('closed', 'Fermé', false, null, 'nowrap', true),
            new Column('labels', 'Étiquettes', false, null, '', true),
            new Column('candidates', 'Hors référentiel', false, null, '', true),
        ];

        return $this->render('core_proposal/index.html.twig', [
            'pager' => $pager,
            'state' => $state,
            'columns' => $columns,
            'links' => $proposals->featureLinks($pager->items),
        ]);
    }

    #[Route('/core/{number}', name: 'core_proposal_show', requirements: ['number' => '\\d+'])]
    public function show(int $number, CoreProposalRepository $proposals, Request $request): Response
    {
        $item = $proposals->findOneBy(['repository' => 'Dolibarr/dolibarr', 'number' => $number]) ?? throw $this->createNotFoundException();
        $links = ArrayList::build($request, 'features', $proposals->featureLinks([$item])[$item->getId()] ?? [], [
            'feature' => static fn ($l) => $l->getFeature()->getLabelFr().' '.$l->getFeature()->getRef(),
            'by' => static fn ($l) => [$l->isValidated() ? 'validated' : 'auto'],
            'confidence' => static fn ($l) => $l->getConfidence(),
        ], 'confidence', 'desc') + ['columns' => [
            new Column('feature', 'Fonctionnalité du référentiel', true, Column::text('feature', 'fonctionnalité…')),
            new Column('by', 'Établi par', false, Column::select('by', ['validated' => 'validé', 'auto' => 'classement auto'])),
            new Column('confidence', 'Confiance', true, null, 'num', true),
        ]];

        return $this->render('core_proposal/show.html.twig', [
            'item' => $item,
            'links' => $links,
            'cited' => $proposals->byNumbers($item->getRefs()),
            'citing' => $proposals->citing($item),
        ]);
    }
}
