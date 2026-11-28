<?php

namespace App\Controller;

use App\Entity\CoreProposal;
use App\Pagination\Pagination;
use App\Pagination\TableState;
use App\Repository\PersonRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class PersonController extends AbstractController
{
    public function __construct(private readonly PersonRepository $people)
    {
    }

    #[Route('/people', name: 'person_index')]
    public function index(Request $request): Response
    {
        $state = TableState::fromRequest($request, [
            'name' => 'p.name',
            'commits' => 'commits',
            'modules' => 'modules',
            'prs' => 'prs',
            'merged' => 'merged',
            'issues' => 'issues',
            'score' => 'p.qualityScore',
            'last_activity' => 'p.lastActivityAt',
            'login' => 'p.login',
        ], 'commits', 'desc');
        $columns = [
            new \App\ListView\Column('name', 'Personne', true, \App\ListView\Column::text('name', 'nom ou pseudo…')),
            new \App\ListView\Column('login', 'GitHub', true, \App\ListView\Column::select('login', ['yes' => 'connu', 'no' => 'inconnu'])),
            new \App\ListView\Column('commits', 'Commits (modules)', true, \App\ListView\Column::select('role', ['committer' => 'committer de modules', 'core_merged' => 'PR mergée au cœur', 'core_pr' => 'PR au cœur', 'core_issue' => 'ticket au cœur']), 'num'),
            new \App\ListView\Column('modules', 'Modules', true, \App\ListView\Column::text('editor', 'éditeur…'), 'num'),
            new \App\ListView\Column('merged', 'PR mergées', true, null, 'num'),
            new \App\ListView\Column('prs', 'PR cœur', true, null, 'num'),
            new \App\ListView\Column('issues', 'Tickets cœur', true, null, 'num'),
            new \App\ListView\Column('score', 'Note', true, null, 'num'),
            new \App\ListView\Column('activity', 'Activité', false, \App\ListView\Column::select('activity', array_map(static fn ($d) => $d[0], \App\Quality\Activity::ACTOR))),
            new \App\ListView\Column('last_activity', 'Dernière activité', true, null, 'nowrap', true),
            new \App\ListView\Column('scored', 'Modules notés', false, null, 'num', true),
        ];

        return $this->render('person/index.html.twig', [
            'pager' => Pagination::fromRequest($request)->query($this->people->listQuery($state)),
            'state' => $state,
            'columns' => $columns,
        ]);
    }

    #[Route('/people/{id}', name: 'person_show', requirements: ['id' => '\d+'])]
    public function show(int $id, EntityManagerInterface $em): Response
    {
        $person = $this->people->find($id) ?? throw $this->createNotFoundException();
        $items = null === $person->getLogin() ? [] : $em->getRepository(CoreProposal::class)->findBy(['authorLogin' => $person->getLogin()], ['createdAt' => 'DESC'], 300);
        $contributions = $this->people->contributions($person);
        $editors = [];
        foreach ($contributions as $c) {
            if (null !== $e = $c->getModule()->getEditor()) {
                $editors[$e->getId()] = $e;
            }
        }

        return $this->render('person/show.html.twig', ['person' => $person, 'contributions' => $contributions, 'items' => $items, 'editors' => $editors]);
    }
}
