<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'RM3985 : hooks et triggers implémentés par un module (lus dans son dépôt)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE module ADD implemented JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE module DROP implemented');
    }
}
