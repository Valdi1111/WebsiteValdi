<?php

namespace App\HoyoverseBundle\Service\Pull;

use App\GamesBundle\Model\Pull\BackupImporterInterface;
use App\GamesBundle\Service\Pull\AbstractPullBackupImporterManager;
use App\HoyoverseBundle\Model\Pull\PullBackupImporterInterface;
use App\HoyoverseBundle\Model\Pull\SelectablePullBackupImporterInterface;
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
        #[AutowireIterator('hoyoverse.pull_backup_importer')]
        iterable $importers,
    ) {
        parent::__construct($importers);
    }

    protected function describe(BackupImporterInterface $importer): array
    {
        return [
            ...parent::describe($importer),
            // The upload lists the sources of the file first (e.g. backup profiles), and the user picks them
            'selectable_sources' => $importer instanceof SelectablePullBackupImporterInterface,
        ];
    }
}
