<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261210153813 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'source_code : avance et retard d\'un fork sur le dépôt dont il vient';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE source_code ADD ahead INT DEFAULT NULL');
        $this->addSql('ALTER TABLE source_code ADD behind INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE source_code DROP ahead');
        $this->addSql('ALTER TABLE source_code DROP behind');
    }
}
