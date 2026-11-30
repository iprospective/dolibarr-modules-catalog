<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261130222632 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Compte GitHub des adresses de commit';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE person_email ADD login VARCHAR(100) DEFAULT NULL');
        $this->addSql('ALTER TABLE person_email ADD login_checked_at DATE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE person_email DROP login');
        $this->addSql('ALTER TABLE person_email DROP login_checked_at');
    }
}
