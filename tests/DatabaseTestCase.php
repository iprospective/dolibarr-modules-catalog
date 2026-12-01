<?php

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Rebuilds the schema of the test database before each test: tests are
 * independent and the collectors are exercised on a clean catalogue.
 */
abstract class DatabaseTestCase extends WebTestCase
{
    protected function resetSchema(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $em->getConnection()->executeStatement('DROP MATERIALIZED VIEW IF EXISTS feature_search'); // depends on feature
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        // the cached pages and dashboard (RM3950) belong to the previous data
        static::getContainer()->get('cache.pages')->clear();
        static::getContainer()->get('cache.dashboard')->clear();
        \App\Account\AppSettings::unload(); // the settings of the previous test

        return $em;
    }
}
