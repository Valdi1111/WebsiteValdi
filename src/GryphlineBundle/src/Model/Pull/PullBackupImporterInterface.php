<?php

namespace App\GryphlineBundle\Model\Pull;

use App\GamesBundle\Model\Pull\BackupImporterInterface;
use App\GamesBundle\Model\Pull\PullBackupValidationResult;
use App\GryphlineBundle\Entity\GryphlineGameProfile;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('gryphline.pull_backup_importer')]
interface PullBackupImporterInterface extends BackupImporterInterface
{
    /**
     * Fast synchronous structural validation before queueing/importing.
     */
    public function validate(string $filePath): PullBackupValidationResult;

    /**
     * Parses and enriches all pull records from the backup file for the target profile.
     *
     * @return list<ImportedPullRecord>
     */
    public function parse(GryphlineGameProfile $profile, string $filePath): array;
}
