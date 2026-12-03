<?php

namespace App\HoyoverseBundle\Message\Profile;

use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage('hoyoverse_pulls')]
class ImportPullsBackupMessage
{
    /**
     * @param list<string>|null $sourceKeys sources of the file chosen by the user (null: the importer's default)
     */
    public function __construct(
        private readonly string $operationId,
        private readonly int $gameProfileId,
        private readonly string $importerKey,
        private readonly string $filePath,
        private readonly bool $deleteFileAfter = true,
        private readonly int $lockAttempt = 0,
        private readonly ?array $sourceKeys = null,
    ) {
    }

    /**
     * @return list<string>|null
     */
    public function getSourceKeys(): ?array
    {
        // A message serialized before this property existed leaves it uninitialized: "??" reads that as null
        return $this->sourceKeys ?? null;
    }

    public function getOperationId(): string
    {
        return $this->operationId;
    }

    public function getGameProfileId(): int
    {
        return $this->gameProfileId;
    }

    public function getImporterKey(): string
    {
        return $this->importerKey;
    }

    public function getFilePath(): string
    {
        return $this->filePath;
    }

    public function shouldDeleteFileAfter(): bool
    {
        return $this->deleteFileAfter;
    }

    public function getLockAttempt(): int
    {
        return $this->lockAttempt;
    }
}
