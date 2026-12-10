<?php

namespace App\Tests\Controller;

use App\Entity\Coverage;
use App\Entity\Feature;
use App\Entity\FeatureLink;
use App\Entity\Module;
use App\Entity\User;
use App\Enum\CoverageDegree;
use App\Enum\CoverageOrigin;
use App\Enum\FeatureLinkType;
use App\Tests\DatabaseTestCase;

/** The context of a class (RM4116): its relations in a paginated, filterable list; its domain as a link. */
final class FeatureContextTest extends DatabaseTestCase
{
    public function testRelationsListAndDomainLink(): void
    {
        $client = static::createClient();
        $em = $this->resetSchema();
        $mk = static function (string $ref, string $label) use ($em) {
            $f = (new Feature($ref, $label))->setOrigin(Feature::ORIGIN_GROUPED)->setDomain('vente/devis');
            $em->persist($f);

            return $f;
        };
        $sign = $mk('g.sign', 'Signature électronique');
        $pdf = $mk('g.pdf', 'Génération PDF');
        $mail = $mk('g.mail', 'Envoi par e-mail');
        foreach (range(1, 30) as $i) {
            $mk('g.other'.$i, 'Autre '.$i); // the same domain: counted, not listed
        }
        $em->persist($l1 = new FeatureLink($sign, $pdf, FeatureLinkType::DependsOn));
        $em->persist($l2 = new FeatureLink($mail, $sign, FeatureLinkType::Includes));
        $sign->getLinks()->add($l1);
        $m = new Module('alpha', '', 'Alpha');
        $em->persist($m);
        $em->persist(new Coverage($m, $pdf, CoverageDegree::Complete, CoverageOrigin::Llm));
        $user = new User('u@acme.example', 'U');
        $em->persist($user);
        $em->flush();
        $em->clear();
        $client->loginUser($em->getRepository(User::class)->findOneBy(['email' => 'u@acme.example']));

        $client->request('GET', '/features/g.sign');
        self::assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('dépend de', $html);
        self::assertStringContainsString('Génération PDF', $html);
        self::assertStringContainsString('fait partie de', $html);
        self::assertStringContainsString('Envoi par e-mail', $html);
        self::assertStringNotContainsString('Autre 7', $html); // no longer the whole domain
        self::assertStringContainsString('32 autre(s) fonctionnalité(s)', $html);

        $client->request('GET', '/features/g.sign', ['ctx' => ['f' => ['rel' => 'part_of']]]);
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Envoi par e-mail', $html);
        self::assertStringNotContainsString('Génération PDF</a>', $html);
    }
}
