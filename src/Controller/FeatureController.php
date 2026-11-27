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
            'pager' => Pagination::fromRequest($request)->query($this->features->searchQuery(
                $query,
                $local,
                $request->query->getString('domain'),
                in_array($kind, ['referential', 'manifest', 'extracted'], true) ? $kind : null,
            )),
            'domains' => $this->features->domains(),
            'domain' => $request->query->getString('domain'),
            'q' => $query,
            'kind' => $kind,
        ]);
    }

    #[Route('/features/classes', name: 'feature_classes', priority: 10)]
    public function classes(Request $request): Response
    {
        $query = $request->query->getString('q');
        $min = max(2, $request->query->getInt('min', 2));
        $domain = $request->query->getString('domain');
        $pager = Pagination::fromRequest($request)->callback(
            $this->features->countClasses($query, $min, $domain),
            fn (int $offset, int $limit) => $this->features->classes($offset, $limit, $query, $min, $domain),
        );

        return $this->render('feature/classes.html.twig', ['pager' => $pager, 'q' => $query, 'min' => $min, 'domain' => $domain, 'domains' => $this->features->domains()]);
    }

    #[Route('/features/graph', name: 'feature_graph', priority: 10)]
    public function graph(Request $request): Response
    {
        $type = \App\Enum\FeatureLinkType::tryFrom($request->query->getString('type'));
        $domain = $request->query->getString('domain');

        return $this->render('feature/graph.html.twig', [
            'pager' => Pagination::fromRequest($request)->query($this->features->linksQuery($type, $domain)),
            'types' => \App\Enum\FeatureLinkType::cases(),
            'type' => $type,
            'domains' => $this->features->domains(),
            'domain' => $domain,
        ]);
    }

    #[Route('/features/{ref}', name: 'feature_show', requirements: ['ref' => '[A-Za-z0-9_.\-]+'])]
    public function show(string $ref, Request $request, \App\Repository\CoreProposalRepository $proposals, \App\Catalog\TextSimilarity $text): Response
    {
        $feature = $this->features->findOneByRef($ref) ?? throw $this->createNotFoundException();
        $implemented = [\App\Enum\CoverageDegree::Complete, \App\Enum\CoverageDegree::Partial];

        // words of the English label (core PR titles are in English), French as a fallback
        $words = $text->tokenize((string) ($feature->getLabelEn() ?? $feature->getLabelFr()));

        return $this->render('feature/show.html.twig', [
            'feature' => $feature,
            'incoming' => $this->features->incomingLinks($feature),
            'members' => $this->features->members($feature),
            'similar' => $this->features->similar($feature),
            'siblings' => $this->features->siblings($feature),
            'stats' => $this->features->coverageStats($feature),
            'pager' => Pagination::fromRequest($request)->query($this->features->coveragesQuery($feature, $implemented)),
            'announced' => $this->features->coveragesQuery($feature, [\App\Enum\CoverageDegree::Announced, \App\Enum\CoverageDegree::Abandoned])->setMaxResults(50)->getQuery()->getResult(),
            'corePrs' => $prLinks = $this->features->coreLinks($feature, \App\Entity\CoreProposal::KIND_PR),
            'coreIssues' => $issueLinks = $this->features->coreLinks($feature, \App\Entity\CoreProposal::KIND_ISSUE),
            'cited' => $proposals->byNumbers(array_merge(...array_map(static fn ($l) => $l->getItem()->getRefs(), $prLinks), ...[[]])),
            // text matches not already linked: leads to check
            'proposals' => $feature->isLocal() ? [] : array_values(array_filter(
                $proposals->matchingTitle($words),
                static fn (array $r) => !in_array($r['proposal']->getNumber(), array_map(static fn ($l) => $l->getItem()->getNumber(), [...$prLinks, ...$issueLinks]), true),
            )),
        ]);
    }
}
