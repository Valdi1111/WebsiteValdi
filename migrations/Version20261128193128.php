<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A Kuro Games account is linked at most once per user: (user_id, account_uid) becomes unique, so two first
 * logins of the same Kuro account at the same time cannot leave two rows.
 */
final class Version20261128193128 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Make (user_id, account_uid) unique on kurogames_account';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE kurogames_account DROP INDEX IDX_kurogames_account_user_uid, ADD UNIQUE INDEX IDX_kurogames_account_user_uid (user_id, account_uid)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE kurogames_account DROP INDEX IDX_kurogames_account_user_uid, ADD INDEX IDX_kurogames_account_user_uid (user_id, account_uid)');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
