<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261129004612 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'RM3958 : logos des éditeurs, avatars des intervenants, captures d\'écran des modules';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE editor ADD logo VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE editor ADD logo_source VARCHAR(512) DEFAULT NULL');
        $this->addSql('ALTER TABLE module ADD screenshots JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE person ADD avatar VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE editor DROP logo');
        $this->addSql('ALTER TABLE editor DROP logo_source');
        $this->addSql('ALTER TABLE module DROP screenshots');
        $this->addSql('ALTER TABLE person DROP avatar');
    }
}
