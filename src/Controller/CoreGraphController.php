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
        // one version of Dolibarr (RM4204), or today's descriptors
        $versions = $graph->versions();
        $v = $request->query->getString('version');
        $major = ctype_digit($v) && \in_array((int) $v, $versions, true) ? (int) $v : null;
        $data = null === $major ? $graph->data() : $graph->versionData($major);

        return $this->render('module/core_graph.html.twig', ['svg' => $graph->svg($all, $rankdir, $major), 'all' => $all, 'rankdir' => $rankdir,
            'nodes' => \count($data['nodes']), 'edges' => \count($data['edges']), 'families' => CoreGraph::FAMILIES,
            'versions' => $versions, 'major' => $major, 'develop' => [] !== $versions ? max($versions) : null, 'changes' => null !== $major ? $graph->changes($major) : null]);
    }
}
