<?php

namespace App\Controller;

use App\Pagination\Pagination;
use App\Repository\FeatureRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class FeatureController extends AbstractController
{
    public function __construct(private readonly FeatureRepository $features)
    {
    }

    #[Route('/features', name: 'feature_index')]
    public function index(Request $request): Response
    {
        $query = $request->query->getString('q');
        $kind = $request->query->getString('kind', 'all');
        $local = match ($kind) {
            'local' => true,
            'catalog' => false,
            default => null,
        };

        return $this->render('feature/index.html.twig', [
            'pager' => Pagination::fromRequest($request)->query($this->features->searchQuery($query, $local)),
            'q' => $query,
            'kind' => $kind,
        ]);
    }

    #[Route('/features/{ref}', name: 'feature_show', requirements: ['ref' => '[A-Za-z0-9_.\-]+'])]
    public function show(string $ref, Request $request): Response
    {
        $feature = $this->features->findOneByRef($ref) ?? throw $this->createNotFoundException();

        return $this->render('feature/show.html.twig', [
            'feature' => $feature,
            'pager' => Pagination::fromRequest($request)->query($this->features->coveragesQuery($feature)),
        ]);
    }
}
