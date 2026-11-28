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
        ], 'commits', 'desc');

        return $this->render('person/index.html.twig', [
            'pager' => Pagination::fromRequest($request)->query($this->people->listQuery($state)),
            'state' => $state,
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
