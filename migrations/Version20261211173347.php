<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Anime download lifecycle: when a download was accepted for its series (the series follows the provider of the most
 * recently accepted download), and for each attempt the automatic retry index, when the retry is due and which worker
 * ran it. Existing rows need no value: a download without acceptance time counts from its creation time, existing
 * attempts are not automatic retries, and a null worker marks attempts started before the download lock existed.
 */
final class Version20261211173347 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Anime downloads: acceptance time, automatic retry index and schedule, worker of each attempt';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE episode_download ADD accepted_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE episode_download_attempt ADD retry_index INT UNSIGNED DEFAULT 0 NOT NULL, ADD scheduled_at DATETIME DEFAULT NULL, ADD worker VARCHAR(100) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE episode_download DROP accepted_at');
        $this->addSql('ALTER TABLE episode_download_attempt DROP retry_index, DROP scheduled_at, DROP worker');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
