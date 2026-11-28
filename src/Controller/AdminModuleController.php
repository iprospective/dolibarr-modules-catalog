<?php

namespace App\Controller;

use App\Catalog\TestModuleDetector;
use App\Repository\ModuleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Decisions of an administrator on a module: test / template module, or a real one. */
#[IsGranted('ROLE_ADMIN')]
final class AdminModuleController extends AbstractController
{
    #[Route('/admin/modules/{key}/test', name: 'admin_module_test', methods: ['POST'], requirements: ['key' => '[a-z0-9_-]+'])]
    public function test(string $key, Request $request, ModuleRepository $modules, TestModuleDetector $detector, EntityManagerInterface $em): Response
    {
        $module = $modules->findOneByKey($key) ?? throw $this->createNotFoundException();
        if ($this->isCsrfTokenValid('submit', $request->request->getString('_token')) && !$module->isCore()) {
            $verdict = $request->request->getString('verdict');
            match ($verdict) {
                'test' => $module->setTestFlag('admin:test'),
                'real' => $module->setTestFlag('admin:real'),
                'auto' => $module->setTestFlag(null !== ($rule = $detector->detect($module)) ? 'auto:'.$rule : null),
                default => null,
            };
            $em->flush();
            $this->addFlash('success', $module->isTest() ? 'Classé comme module de test : il n\'est plus compté.' : 'Classé comme vrai module.');
        }

        return $this->redirectToRoute('module_show', ['key' => $key]);
    }
}
