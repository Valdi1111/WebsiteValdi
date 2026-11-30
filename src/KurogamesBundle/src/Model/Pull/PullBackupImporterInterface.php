<?php

namespace App\KurogamesBundle\Model\Pull;

use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Model\Game\GameInterface;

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
