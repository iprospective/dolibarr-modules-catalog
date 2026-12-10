<?php

namespace App\Controller;

use App\Quality\QualityScorer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** How the quality score is computed, and the statistics API of the editors. */
final class QualityController extends AbstractController
{
    #[Route('/qualite', name: 'quality_help')]
    public function help(QualityScorer $scorer): Response
    {
        return $this->render('quality/help.html.twig', ['criteria' => QualityScorer::CRITERIA, 'current' => $scorer->currentMajor(), 'code_rules' => \App\Analysis\CodeRules::RULES, 'audit_rules' => \App\Quality\Audit\CodeAudit::RULES]);
    }
}
