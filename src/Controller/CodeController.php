<?php

namespace App\Controller;

use App\Code\CodeMirror;
use App\Entity\Module;
use App\Entity\SourceCode;
use App\Repository\ModuleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The code of a module as its repository holds it at its last commit (RM4065), for the signed-in
 * members: the files of its directory, each one readable, the whole as a zip. Served from our mirror:
 * nothing is asked to GitHub while browsing. A file is shown as escaped text or downloaded, never
 * served as a page.
 */
#[IsGranted('ROLE_USER')]
final class CodeController extends AbstractController
{
    public function __construct(private readonly ModuleRepository $modules, private readonly EntityManagerInterface $em, private readonly CodeMirror $mirror)
    {
    }

    #[Route('/modules/{key}/code', name: 'module_code', requirements: ['key' => '[a-z0-9_-]+'])]
    public function index(string $key, Request $request): Response
    {
        [$module, $codes] = $this->codes($key);
        $current = $this->pick($codes, $request->query->getInt('source'));
        $files = [];
        $error = null;
        if (null !== $current && null !== $current->getCommit()) {
            try {
                $files = $this->relative($current, $this->mirror->files($current->getRepository(), $current->getPath()));
            } catch (\Throwable) {
                $error = 'Le code de cette source n\'est pas disponible pour le moment.';
            }
        }

        return $this->render('module/code.html.twig', ['module' => $module, 'codes' => $codes, 'current' => $current, 'files' => $files, 'error' => $error]);
    }

    #[Route('/modules/{key}/code/{id}/fichier', name: 'module_code_file', requirements: ['key' => '[a-z0-9_-]+', 'id' => '\d+'])]
    public function show(string $key, int $id, Request $request): Response
    {
        [$module, $codes] = $this->codes($key);
        $code = $codes[$id] ?? throw $this->createNotFoundException();
        $file = $this->find($code, $request->query->getString('f'));
        $raw = $request->query->getBoolean('brut');
        if (!$raw && $file['size'] > CodeMirror::MAX_FILE) {
            return $this->render('module/code_file.html.twig', ['module' => $module, 'current' => $code, 'file' => $file, 'text' => null, 'why' => 'trop volumineux pour être affiché']);
        }
        $content = $this->mirror->blob($code->getRepository(), $file['oid']);
        if ($raw) {
            $response = new Response($content, 200, ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff']);
            $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, basename($file['name']), 'fichier'));

            return $response;
        }
        $binary = str_contains(substr($content, 0, 8000), "\0") || !mb_check_encoding($content, 'UTF-8') && !mb_check_encoding(mb_convert_encoding($content, 'UTF-8', 'ISO-8859-1'), 'UTF-8');

        return $this->render('module/code_file.html.twig', ['module' => $module, 'current' => $code, 'file' => $file,
            'text' => $binary ? null : (mb_check_encoding($content, 'UTF-8') ? $content : mb_convert_encoding($content, 'UTF-8', 'ISO-8859-1')),
            'why' => $binary ? 'fichier binaire' : null]);
    }

    #[Route('/modules/{key}/code/{id}/archive', name: 'module_code_zip', requirements: ['key' => '[a-z0-9_-]+', 'id' => '\d+'])]
    public function zip(string $key, int $id): Response
    {
        [$module, $codes] = $this->codes($key);
        $code = $codes[$id] ?? throw $this->createNotFoundException();
        $target = tempnam(sys_get_temp_dir(), 'dmc-zip-');
        try {
            $this->mirror->zip($code->getRepository(), $code->getPath(), $this->mirror->files($code->getRepository(), $code->getPath()), $module->getModuleKey(), $target);
        } catch (\Throwable $e) {
            @unlink($target);
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('module_code', ['key' => $key, 'source' => $id]);
        }
        $name = sprintf('%s-%s.zip', $module->getModuleKey(), substr((string) $code->getCommit(), 0, 8));

        return (new BinaryFileResponse($target, 200, ['Content-Type' => 'application/zip']))
            ->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $name)
            ->deleteFileAfterSend();
    }

    /** @return array{Module, array<int, SourceCode>} the module and the code of its sources, the most recent first */
    private function codes(string $key): array
    {
        $module = $this->modules->findOneByKey($key) ?? throw $this->createNotFoundException();
        $codes = $this->em->createQueryBuilder()->select('c', 's')->from(SourceCode::class, 'c')->join('c.source', 's')
            ->where('s.module = :m')->setParameter('m', $module)->orderBy('c.committedAt', 'DESC')->getQuery()->getResult();
        $out = [];
        foreach ($codes as $c) {
            $out[$c->getId()] = $c;
        }

        return [$module, $out];
    }

    /** @param array<int, SourceCode> $codes */
    private function pick(array $codes, int $id): ?SourceCode
    {
        if (isset($codes[$id])) {
            return $codes[$id];
        }
        foreach ($codes as $c) {
            if (null !== $c->getCommit()) {
                return $c;
            }
        }

        return null;
    }

    /** @return array{name: string, oid: string, size: int} */
    private function find(SourceCode $code, string $name): array
    {
        foreach ($this->relative($code, $this->mirror->files($code->getRepository(), $code->getPath())) as $f) {
            if ($f['name'] === $name) {
                return $f;
            }
        }
        throw $this->createNotFoundException();
    }

    /**
     * @param list<array{path: string, oid: string, size: int}> $files
     *
     * @return list<array{name: string, oid: string, size: int}> names relative to the directory of the module
     */
    private function relative(SourceCode $code, array $files): array
    {
        $prefix = '' === $code->getPath() ? '' : $code->getPath().'/';

        return array_map(static fn ($f) => ['name' => str_starts_with($f['path'], $prefix) ? substr($f['path'], \strlen($prefix)) : $f['path'], 'oid' => $f['oid'], 'size' => $f['size']], $files);
    }
}
