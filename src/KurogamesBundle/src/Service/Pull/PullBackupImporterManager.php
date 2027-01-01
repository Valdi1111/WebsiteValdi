<?php

namespace App\KurogamesBundle\Service\Pull;

use App\GamesBundle\Service\Pull\AbstractPullBackupImporterManager;
use App\KurogamesBundle\Model\Pull\PullBackupImporterInterface;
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
        #[AutowireIterator('kurogames.pull_backup_importer')]
        iterable $importers,
    ) {
        parent::__construct($importers);
    }
}
