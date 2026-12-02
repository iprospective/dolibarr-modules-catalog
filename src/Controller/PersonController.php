<?php

namespace App\Controller;

use App\ListView\ArrayList;
use App\ListView\Column;
use App\Quality\Activity;
use App\Entity\CoreProposal;
use App\Entity\Person;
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
            new \App\ListView\Column('avatar', 'Avatar', false, null, 'logo-cell'),
            new \App\ListView\Column('login', 'GitHub', true, \App\ListView\Column::select('login', ['yes' => 'connu', 'no' => 'inconnu'])),
            new \App\ListView\Column('editors', 'Éditeurs', false, \App\ListView\Column::text('member', 'éditeur…')),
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
    public function show(int $id, EntityManagerInterface $em, Request $request): Response
    {
        $person = $this->people->find($id) ?? throw $this->createNotFoundException();
        if (null !== $person->getOwner()) {
            // an account of another person (RM3976): the page of the person
            return $this->redirectToRoute('person_show', ['id' => $person->getOwner()->getId()], Response::HTTP_MOVED_PERMANENTLY);
        }
        $accounts = $this->people->accounts($person);
        $logins = array_values(array_filter(array_map(static fn (Person $a) => $a->getLogin(), $accounts)));
        $items = [] === $logins ? [] : $em->getRepository(CoreProposal::class)->findBy(['authorLogin' => $logins], ['createdAt' => 'DESC']);
        $contributions = $this->people->contributions($person);
        $editors = [];
        foreach ($contributions as $c) {
            if (null !== $e = $c->getModule()->getEditor()) {
                $editors[$e->getId()] = $e;
            }
        }
        $kind = static fn (CoreProposal $p) => 'issue' === $p->getKind() ? 'issue' : $p->getState();
        $lists = [
            'contributions' => ArrayList::build($request, 'contributions', $contributions, [
                'module' => static fn ($c) => $c->getModule()->getName(),
                'editor' => static fn ($c) => $c->getModule()->getEditor()?->getName(),
                'commits' => static fn ($c) => $c->getCommits(),
                'first' => static fn ($c) => $c->getFirstAt()?->format('Y-m-d'),
                'last' => static fn ($c) => $c->getLastAt()?->format('Y-m-d'),
                'score' => static fn ($c) => $c->getModule()->getQualityScore(),
                'lifecycle' => static fn ($c) => [$c->getModule()->getLifecycle()],
            ], 'commits', 'desc') + ['columns' => [
                new Column('module', 'Module', true, Column::text('module', 'module…')),
                new Column('editor', 'Éditeur', true, Column::text('editor', 'éditeur…')),
                new Column('commits', 'Commits', true, null, 'num'),
                new Column('last', 'Période', true, null, 'nowrap'),
                new Column('score', 'Score', true, null, 'num'),
                new Column('lifecycle', 'Cycle de vie', false, Column::select('lifecycle', array_map(static fn ($d) => $d[0], Activity::MODULE))),
                new Column('first', 'Premier commit', true, null, 'nowrap', true),
            ]],
            'core' => ArrayList::build($request, 'core', $items, [
                'number' => static fn (CoreProposal $p) => $p->getNumber(),
                'title' => static fn (CoreProposal $p) => $p->getTitle(),
                'kind' => static fn (CoreProposal $p) => [$kind($p)],
                'created' => static fn (CoreProposal $p) => $p->getCreatedAt()->format('Y-m-d'),
                'closed' => static fn (CoreProposal $p) => $p->getClosedAt()?->format('Y-m-d'),
            ], 'created', 'desc') + ['columns' => [
                new Column('number', '#', true, Column::text('number', 'n°…'), 'num'),
                new Column('title', 'Titre', true, Column::text('title', 'titre…')),
                new Column('kind', 'Nature', false, Column::select('kind', ['merged' => 'PR mergée', 'open' => 'PR ouverte', 'closed_unmerged' => 'PR non mergée', 'issue' => 'ticket'])),
                new Column('created', 'Créé', true, null, 'nowrap'),
                new Column('closed', 'Fermé', true, null, 'nowrap', true),
            ]],
        ];

        return $this->render('person/show.html.twig', ['person' => $person, 'lists' => $lists, 'editors' => $editors, 'accounts' => $accounts,
            'links' => $em->getRepository(\App\Entity\PersonLink::class)->findBy(['accountKey' => array_map(static fn (Person $a) => $a->getAccountKey(), $accounts)], ['createdAt' => 'DESC'])]);
    }
}
