<?php

namespace App\Controller;

use App\Graph\CoreGraph;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** The graph of the dependencies between the modules of the core (RM4161). */
final class CoreGraphController extends AbstractController
{
    #[Route('/coeur/graphe', name: 'core_graph')]
    public function index(Request $request, CoreGraph $graph): Response
    {
        $all = $request->query->getBoolean('tous');
        $rankdir = \in_array($request->query->getString('sens'), ['LR', 'TB'], true) ? $request->query->getString('sens') : 'LR';
        $data = $graph->data();

        return $this->render('module/core_graph.html.twig', ['svg' => $graph->svg($all, $rankdir), 'all' => $all, 'rankdir' => $rankdir,
            'nodes' => \count($data['nodes']), 'edges' => \count($data['edges']), 'families' => CoreGraph::FAMILIES]);
    }
}
