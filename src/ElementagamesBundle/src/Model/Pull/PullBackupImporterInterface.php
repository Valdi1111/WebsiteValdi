<?php

namespace App\ElementagamesBundle\Model\Pull;

use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\GamesBundle\Model\Pull\BackupImporterInterface;

/**
 * Pull history importer for one third-party export format (tagged via _instanceof in services.yaml).
 */
interface PullBackupImporterInterface extends BackupImporterInterface
{
    /**
     * Maximum number of files accepted in one upload (1 = single file, sent as "file" by the shared import drawer).
     */
    public function getMaxFiles(): int;

    /**
     * Fast structural validation of one file, run synchronously before queueing.
     *
     * @throws \InvalidArgumentException with a user-facing message when the file is not importable
     */
    public function inspect(string $filePath): PullFileInspection;

    /**
     * Reads every banner of one file for the target profile. A banner that cannot be read carries its error and no
     * records; the others are imported.
     *
     * @return list<ImportedPullBanner>
     *
     * @throws \InvalidArgumentException with a user-facing message when the file is not importable
     */
    public function parse(ElementagamesGameProfile $profile, string $filePath): array;
}
