<?php

namespace App\KurogamesBundle\Model\Pull;

use App\GamesBundle\Model\Pull\BackupImporterInterface;
use App\GamesBundle\Model\Pull\PullFileInspection;
use App\KurogamesBundle\Entity\KurogamesGameProfile;

/**
 * Pull history importer for one third-party export format (tagged via _instanceof in services.yaml).
 */
interface PullBackupImporterInterface extends BackupImporterInterface
{
    /**
     * Fast structural validation of the file, run synchronously before queueing.
     *
     * @throws \InvalidArgumentException with a user-facing message when the file is not importable
     */
    public function inspect(string $filePath): PullFileInspection;

    /**
     * Parses all the records of the file for the target profile: server wall clock, position in the second.
     *
     * @return list<ConveneRecord> newest first within each banner type
     *
     * @throws \InvalidArgumentException with a user-facing message when the file is not importable
     */
    public function parse(KurogamesGameProfile $profile, string $filePath): array;
}
