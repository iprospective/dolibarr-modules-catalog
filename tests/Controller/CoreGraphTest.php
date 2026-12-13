<?php

namespace App\Tests\Controller;

use App\Entity\Module;
use App\Entity\ModuleDependency;
use App\Enum\DependencyType;
use App\Tests\DatabaseTestCase;

/** The graph of the core (RM4161): drawn by Graphviz, a node a link, the neighbourhood on the page of a module. */
final class CoreGraphTest extends DatabaseTestCase
{
    public function testGraphAndNeighbourhood(): void
    {
        if (null === shell_exec('command -v dot')) {
            self::markTestSkipped('Graphviz absent');
        }
        $client = static::createClient();
        $em = $this->resetSchema();
        foreach (['societe' => 'crm', 'facture' => 'financial', 'banque' => 'financial'] as $k => $family) {
            $m = (new Module($k, '', ucfirst($k)))->setCore(true)->setFamily($family);
            $em->persist($m);
            $mods[$k] = $m;
        }
        $em->persist(new ModuleDependency($mods['facture'], DependencyType::Depends, 'modSociete'));
        $em->persist(new ModuleDependency($mods['banque'], DependencyType::Depends, 'modFacture'));
        $em->flush();

        $client->request('GET', '/coeur/graphe');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('svg.core-graph');
        self::assertStringContainsString('xlink:href="/modules/facture"', (string) $client->getResponse()->getContent());

        // on the page of a module of the core: what it needs, and what that brings along
        $client->request('GET', '/modules/banque');
        self::assertSelectorTextContains('#dependances-coeur + p', 'Il dépend de 1 module(s) du cœur, et l\'activer en entraîne 1 autre(s) par ricochet');
    }
}
