<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add income or savings outcome type to Independent Age actions.';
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
                ->hasColumn('outcome_type'),
            'The outcome_type column already exists. Review migration status.'
        );

        $this->addSql(
            'ALTER TABLE independent_age_action '
            . 'ADD outcome_type VARCHAR(20) DEFAULT NULL'
        );
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException(
            'Automatic rollback is disabled to protect recorded outcome types.'
        );
    }
}