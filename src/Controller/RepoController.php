<?php

namespace App\Controller;

use App\Account\AppSettings;
use App\Repo\DoliModsIndex;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The index of the catalogue for the Dolibarr module MMI DoliMods: a repository of modules an instance can
 * add (the modules installable from their original git repository). Opens the catalogue to other tools:
 * served only when the administrators publish it (setting dolimods_index_public, D091), from its cache
 * file, built on the first request when missing.
 */
final class RepoController extends AbstractController
{
    #[Route('/repo/index.json', name: 'repo_index', methods: ['GET'])]
    public function index(AppSettings $settings, DoliModsIndex $index): Response
    {
        if (!$settings->get('dolimods_index_public')) {
            throw $this->createNotFoundException();
        }
        if (!is_file($index->file())) {
            $index->write();
        }
        $r = new BinaryFileResponse($index->file(), 200, ['Content-Type' => 'application/json; charset=UTF-8']);
        $r->setPublic();
        $r->setMaxAge(3600);
        $r->setAutoEtag();

        return $r;
    }
}
