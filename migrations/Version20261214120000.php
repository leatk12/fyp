<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add appointment performer to Independent Age actions.';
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
            !$schema->hasTable('independent_age_action'),
            'The independent_age_action table does not exist.'
        );

        $this->abortIf(
            $schema->getTable('independent_age_action')
                ->hasColumn('performed_by'),
            'The performed_by column already exists. Review migration status.'
        );

        $this->addSql(
            'ALTER TABLE independent_age_action '
            . 'ADD performed_by VARCHAR(30) DEFAULT NULL'
        );
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException(
            'Automatic rollback is disabled to protect recorded performers.'
        );
    }
}