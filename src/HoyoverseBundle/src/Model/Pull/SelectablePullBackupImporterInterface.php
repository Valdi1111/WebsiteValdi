<?php

namespace App\HoyoverseBundle\Model\Pull;

use App\GamesBundle\Model\Pull\PullBackupSource;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;

/**
 * Backup importer whose files hold several sources (e.g. the profiles of a Star Rail Station backup): the user picks
 * which ones to import.
 */
interface SelectablePullBackupImporterInterface extends PullBackupImporterInterface
{
    /**
     * Sources found in a file that passed validate().
     *
     * @return list<PullBackupSource>
     *
     * @throws \InvalidArgumentException when the file is not a valid backup
     */
    public function listSources(string $filePath): array;

    /**
     * Same as parse(), limited to the given sources. A pull found in more than one source is returned once.
     *
     * @param list<string> $sourceKeys
     *
     * @return list<ImportedPullRecord>
     *
     * @throws \InvalidArgumentException when the file is not a valid backup, or a key is not one of its sources
     */
    public function parseSources(HoyoverseGameProfile $profile, string $filePath, array $sourceKeys): array;
}
