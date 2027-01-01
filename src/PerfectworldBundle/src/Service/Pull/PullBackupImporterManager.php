<?php

namespace App\PerfectworldBundle\Service\Pull;

use App\GamesBundle\Model\Pull\BackupImporterInterface;
use App\GamesBundle\Service\Pull\AbstractPullBackupImporterManager;
use App\PerfectworldBundle\Model\Pull\PullBackupImporterInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * @extends AbstractPullBackupImporterManager<PullBackupImporterInterface>
 */
class PullBackupImporterManager extends AbstractPullBackupImporterManager
{
    /**
     * @param iterable<PullBackupImporterInterface> $importers
     */
    public function __construct(
        #[AutowireIterator('perfectworld.pull_backup_importer')]
        iterable $importers,
    ) {
        parent::__construct($importers);
    }

    /**
     * "multiple" and "max_files" switch the import drawer to several files in one upload.
     */
    protected function describe(BackupImporterInterface $importer): array
    {
        return [
            ...parent::describe($importer),
            'multiple' => $importer->getMaxFiles() > 1,
            'max_files' => $importer->getMaxFiles(),
        ];
    }
}
