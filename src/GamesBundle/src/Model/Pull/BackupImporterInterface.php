<?php

namespace App\GamesBundle\Model\Pull;

/**
 * What the pulls page shows of a backup importer. Each provider extends it in its PullBackupImporterInterface with how a
 * file is checked and read, which is typed on its own entities.
 */
interface BackupImporterInterface
{
    public static function getKey(): string;

    public function getLabel(): string;

    public function getDescription(): string;

    /**
     * Accepted file extensions (e.g. ['.json'], ['.csv']).
     *
     * @return list<string>
     */
    public function getAcceptedExtensions(): array;

    /**
     * Game services this importer applies to.
     *
     * @return list<class-string>
     */
    public static function getSupportedGameServices(): array;
}
