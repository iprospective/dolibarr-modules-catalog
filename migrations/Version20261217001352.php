<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261217001352 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'feature : nombre de modules et de PR stockés (tri et filtres de la liste)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE feature ADD module_count INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE feature ADD core_count INT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE feature DROP module_count');
        $this->addSql('ALTER TABLE feature DROP core_count');
    }
}
