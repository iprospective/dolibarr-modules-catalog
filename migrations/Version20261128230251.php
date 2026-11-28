<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261128230251 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'RM3947 : README et changelog des modules (lus dans leurs dépôts)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE module ADD readme TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE module ADD changelog TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE module ADD docs JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE module DROP readme');
        $this->addSql('ALTER TABLE module DROP changelog');
        $this->addSql('ALTER TABLE module DROP docs');
    }
}
