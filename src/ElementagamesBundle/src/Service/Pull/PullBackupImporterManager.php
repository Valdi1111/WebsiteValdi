<?php

namespace App\ElementagamesBundle\Service\Pull;

use App\ElementagamesBundle\Model\Pull\PullBackupImporterInterface;
use App\GamesBundle\Model\Pull\BackupImporterInterface;
use App\GamesBundle\Service\Pull\AbstractPullBackupImporterManager;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * @extends AbstractPullBackupImporterManager<PullBackupImporterInterface>
 */
class PullBackupImporterManager extends AbstractPullBackupImporterManager
{
    /**
     * Largest export file accepted: a six-month history is well under 1 MiB, and the cap keeps the decoded file far
     * from the memory limit (the other providers accept 25 MiB, for multi-game backups).
     */
    public const int MAX_UPLOAD_BYTES = 5 * 1024 * 1024;

    /**
     * @param iterable<PullBackupImporterInterface> $importers
     */
    public function __construct(
        #[AutowireIterator('elementagames.pull_backup_importer')]
        iterable $importers,
    ) {
        parent::__construct($importers);
    }

    /**
     * "multiple" and "max_files" switch the import drawer to several files in one upload, "max_size_mb" is the size it shows.
     */
    protected function describe(BackupImporterInterface $importer): array
    {
        return [
            ...parent::describe($importer),
            'multiple' => $importer->getMaxFiles() > 1,
            'max_files' => $importer->getMaxFiles(),
            'max_size_mb' => intdiv(self::MAX_UPLOAD_BYTES, 1024 * 1024),
        ];
    }
}
