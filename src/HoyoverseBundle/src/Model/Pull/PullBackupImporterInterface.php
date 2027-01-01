<?php

namespace App\HoyoverseBundle\Model\Pull;

use App\GamesBundle\Model\Pull\BackupImporterInterface;
use App\GamesBundle\Model\Pull\PullBackupValidationResult;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('hoyoverse.pull_backup_importer')]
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
    public function parse(HoyoverseGameProfile $profile, string $filePath): array;
}
