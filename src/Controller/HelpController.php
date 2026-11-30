<?php

namespace App\Controller;

use App\Help\CodeMap;
use App\Help\HelpDocs;
use App\Help\SchemaMap;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Help menu (RM3990): how the tool is built — overview, database, code, and the documents of the repository. */
final class HelpController extends AbstractController
{
    public function __construct(private readonly HelpDocs $docs)
    {
    }

    #[Route('/aide', name: 'help_index')]
    public function index(): Response
    {
        $section = fn (string $title) => null !== ($md = $this->docs->section('readme', $title)) ? $this->docs->render($md, 'readme') : null;

        return $this->render('help/index.html.twig', [
            'features' => $section('Ce que fait l\'outil'),
            'stack' => $section('Pile'),
        ]);
    }

    #[Route('/aide/schema', name: 'help_schema')]
    public function schema(SchemaMap $schema): Response
    {
        return $this->render('help/schema.html.twig', ['groups' => $schema->groups(), 'labels' => SchemaMap::GROUPS]);
    }

    #[Route('/aide/code', name: 'help_code')]
    public function code(CodeMap $code): Response
    {
        return $this->render('help/code.html.twig', [
            'folders' => $code->folders(), 'routes' => $code->routes(), 'commands' => $code->commands(), 'assets' => $code->assets(),
        ]);
    }

    #[Route('/aide/{doc}', name: 'help_doc', requirements: ['doc' => 'readme|changelog|roadmap|donnees|comptes'])]
    public function doc(string $doc): Response
    {
        $md = $this->docs->markdown($doc) ?? throw $this->createNotFoundException();

        return $this->render('help/doc.html.twig', [
            'doc' => $doc, 'title' => HelpDocs::DOCS[$doc][1], 'file' => HelpDocs::DOCS[$doc][0],
            'html' => $this->docs->render($md, $doc), 'repository' => HelpDocs::REPOSITORY,
        ]);
    }
}
