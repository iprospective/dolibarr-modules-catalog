<?php

namespace App\Twig;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * breadcrumb_section(route): the section of a page for the default breadcrumb
 * "Dashboard › <section> › <page>" — [label, url], or null for the dashboard itself.
 */
final class BreadcrumbExtension extends AbstractExtension
{
    /** route prefix => [label, route of the section page] (first match wins) */
    private const SECTIONS = [
        'home' => null,
        'module_' => ['Modules', 'module_index'],
        'quality_' => ['Modules', 'module_index'],
        'editor_' => ['Éditeurs', 'editor_index'],
        'person_' => ['Intervenants', 'person_index'],
        'feature_' => ['Fonctionnalités', 'feature_classes'],
        'who_' => ['Qui a travaillé sur… ?', 'who_worked_on'],
        'core_proposal_' => ['Cœur : PR et tickets', 'core_proposal_index'],
        'community_' => ['Communauté', 'community_partners'],
        'account_' => ['Mon compte', 'account_settings'],
        'admin_' => ['Administration', 'admin_users'],
    ];

    public function __construct(private readonly UrlGeneratorInterface $urls)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('breadcrumb_section', $this->section(...))];
    }

    /** @return array{label: string, url: string}|null */
    public function section(?string $route): ?array
    {
        foreach (self::SECTIONS as $prefix => $section) {
            if (null !== $route && ($route === $prefix || str_starts_with($route, $prefix))) {
                return null === $section ? null : ['label' => $section[0], 'url' => $this->urls->generate($section[1])];
            }
        }

        return null;
    }
}
