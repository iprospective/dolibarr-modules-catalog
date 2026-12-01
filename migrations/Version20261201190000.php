<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Search\FeatureSearch;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Full-text index of the classes of features, with their formulations (materialized view). */
final class Version20261201190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'feature_search : recherche plein texte des classes de fonctionnalités';
    }

    public function up(Schema $schema): void
    {
        foreach (FeatureSearch::createStatements() as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP MATERIALIZED VIEW IF EXISTS feature_search');
    }
}
