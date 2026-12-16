<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261216001306 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'module_similarity : scores du texte et des fonctionnalités, séparés';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE module_similarity ADD text_score DOUBLE PRECISION DEFAULT NULL');
        $this->addSql('ALTER TABLE module_similarity ADD feature_score DOUBLE PRECISION DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE module_similarity DROP text_score');
        $this->addSql('ALTER TABLE module_similarity DROP feature_score');
    }
}
