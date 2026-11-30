<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261116120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add optional disability or health condition to Hub records.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            !($this->connection->getDatabasePlatform()
                instanceof AbstractMySQLPlatform),
            'This migration is intended for MySQL or MariaDB.'
        );

        $this->abortIf(
            !$schema->hasTable('hub_record'),
            'The hub_record table does not exist.'
        );

        $this->abortIf(
            $schema->getTable('hub_record')->hasColumn('disability'),
            'The disability column already exists. Review migration status.'
        );

        $this->addSql(
            'ALTER TABLE hub_record '
            . 'ADD disability VARCHAR(120) DEFAULT NULL'
        );
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException(
            'Automatic rollback is disabled to protect recorded disability data.'
        );
    }
}