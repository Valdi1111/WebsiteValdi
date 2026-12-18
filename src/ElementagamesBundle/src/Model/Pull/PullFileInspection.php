<?php

namespace App\ElementagamesBundle\Model\Pull;

/**
 * Header-level summary of an export file, used to validate an upload and pre-fill the progress tracker.
 */
final readonly class PullFileInspection
{
    /**
     * @param string|null                                                      $gameUid  Role id of the file, null when it has none
     * @param string|null                                                      $worldId  Server id of the file, null when it has none
     * @param array<string, array{pool_id: string, name: string, count: int, complete: bool}> $banners By pool id
     */
    public function __construct(
        public ?string $gameUid,
        public ?string $worldId,
        public string $exporterVersion,
        public array $banners,
    ) {
    }

    public function getTotalCount(): int
    {
        return array_sum(array_column($this->banners, 'count'));
    }

    /**
     * Why the file cannot go to the profile (another role or another server), null when it can. A value missing on
     * either side is not compared.
     */
    public function getProfileMismatch(?string $profileGameUid, ?string $profileServerId): ?string
    {
        if ($this->gameUid !== null && $profileGameUid !== null && $this->gameUid !== $profileGameUid) {
            return sprintf('This export belongs to another role (role id %s, this profile is %s).', $this->gameUid, $profileGameUid);
        }
        if ($this->worldId !== null && $profileServerId !== null && $this->worldId !== $profileServerId) {
            return sprintf('This export belongs to another server (world id %s, this profile is on %s).', $this->worldId, $profileServerId);
        }

        return null;
    }
}
