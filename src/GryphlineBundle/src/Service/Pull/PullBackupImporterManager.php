<?php

namespace App\GryphlineBundle\Service\Pull;

use App\GamesBundle\Service\Pull\AbstractPullBackupImporterManager;
use App\GryphlineBundle\Model\Pull\PullBackupImporterInterface;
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
        #[AutowireIterator('gryphline.pull_backup_importer')]
        iterable $importers,
    ) {
        parent::__construct($importers);
    }
}
