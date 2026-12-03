<?php

namespace App\GamesBundle\Model\Pull;

/**
 * One part of a backup file that the user can choose to import (e.g. a profile of a Star Rail Station backup).
 */
final readonly class PullBackupSource
{
    public function __construct(
        public string $key,
        public string $name,
        public int $pullCount,
        public bool $active = false,
        public ?\DateTimeImmutable $firstPulledAt = null,
        public ?\DateTimeImmutable $lastPulledAt = null,
    ) {
    }

    /**
     * @return array{key: string, name: string, pull_count: int, active: bool, first_pulled_at: ?string, last_pulled_at: ?string}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'name' => $this->name,
            'pull_count' => $this->pullCount,
            'active' => $this->active,
            'first_pulled_at' => $this->firstPulledAt?->format(\DateTimeInterface::ATOM),
            'last_pulled_at' => $this->lastPulledAt?->format(\DateTimeInterface::ATOM),
        ];
    }
}
