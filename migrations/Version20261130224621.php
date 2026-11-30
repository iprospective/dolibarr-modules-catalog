<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261130224621 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Période des membres d\'un éditeur';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE editor_member ADD since DATE DEFAULT NULL');
        $this->addSql('ALTER TABLE editor_member ADD until DATE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE editor_member DROP since');
        $this->addSql('ALTER TABLE editor_member DROP until');
    }
}
