<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261130181717 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'DevCamps : page d\'inscription, annulation';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE devcamp ADD page_url VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE devcamp ADD cancelled BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE devcamp DROP page_url');
        $this->addSql('ALTER TABLE devcamp DROP cancelled');
    }
}
