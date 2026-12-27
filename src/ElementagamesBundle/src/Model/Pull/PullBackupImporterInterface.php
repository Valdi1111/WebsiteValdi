<?php

namespace App\ElementagamesBundle\Model\Pull;

use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Model\Game\GameInterface;

/**
 * Pull history importer for one third-party export format (tagged via _instanceof in services.yaml).
 */
interface PullBackupImporterInterface
{
    public static function getKey(): string;

    public function getLabel(): string;

    public function getDescription(): string;

    /**
     * Accepted file extensions (e.g. ['.json']).
     *
     * @return list<string>
     */
    public function getAcceptedExtensions(): array;

    /**
     * Game services this importer applies to.
     *
     * @return list<class-string<GameInterface>>
     */
    public static function getSupportedGameServices(): array;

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
