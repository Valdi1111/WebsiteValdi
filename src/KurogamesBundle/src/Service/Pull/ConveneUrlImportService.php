<?php

namespace App\KurogamesBundle\Service\Pull;

use App\GamesBundle\Exception\PullProfileLockedException;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Entity\KurogamesPull;
use App\KurogamesBundle\Exception\KurogamesException;
use App\KurogamesBundle\Exception\KurogamesRecordExpiredException;
use App\KurogamesBundle\Model\ConveneUrl;
use App\KurogamesBundle\Model\Pull\ConveneMergeResult;
use App\KurogamesBundle\Model\Pull\ConveneRecord;
use App\KurogamesBundle\Service\Sdk\KurogamesSdkClient;
use Symfony\Component\Lock\LockFactory;

/**
 * Imports the convene history of one banner type of a game profile from a pasted history URL: one request to the
 * convene record API (it has no pagination: the whole 6-month history of the type comes back, newest first), then
 * the merge of ConveneRecordMerger, under the profile lock.
 */
class ConveneUrlImportService
{
    private const float LOCK_TTL_SECONDS = 120.0;

    /** "resourceType" of the records in English (the language the client asks for) => stored resource type */
    private const array RESOURCE_TYPES = [
        'resonator' => KurogamesPull::RESOURCE_TYPE_RESONATOR,
        'weapon' => KurogamesPull::RESOURCE_TYPE_WEAPON,
    ];

    public function __construct(
        private readonly KurogamesSdkClient $sdkClient,
        private readonly ConveneRecordMerger $merger,
        private readonly LockFactory $lockFactory,
    ) {
    }

    /**
     * @throws PullProfileLockedException      when another pull operation holds the profile lock (nothing was requested)
     * @throws KurogamesRecordExpiredException when the record id of the URL has expired
     * @throws KurogamesException              when the API cannot be read
     * @throws \UnexpectedValueException       when the records cannot be merged (unexpected format, identity conflict)
     */
    public function importType(KurogamesGameProfile $profile, ConveneUrl $url, int $cardPoolType): ConveneMergeResult
    {
        $profileId = (int) $profile->getId();
        $lock = $this->lockFactory->createLock(ConveneRecordMerger::getProfileLockKey($profileId), self::LOCK_TTL_SECONDS);
        if (!$lock->acquire(false)) {
            throw new PullProfileLockedException(\sprintf('Another pull operation is running for profile #%d. Try again in a moment.', $profileId));
        }

        try {
            $records = self::normalize($cardPoolType, $this->sdkClient->queryConveneRecords($url, $cardPoolType));

            return $this->merger->merge($profile, $cardPoolType, $records, static function () use ($lock): void {
                $lock->refresh(self::LOCK_TTL_SECONDS);
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * Records of the API answer for one type, as returned (newest first), normalized for the merge. The position in
     * the second is the index among the records sharing the same time, in the order of the answer. The
     * "cardPoolType" text of the records is localized and sometimes wrong: the requested type is used.
     *
     * @param list<array<string, mixed>> $rawRecords
     *
     * @return list<ConveneRecord>
     *
     * @throws \UnexpectedValueException when a record has an unexpected shape: skipping it would shift the positions
     */
    public static function normalize(int $cardPoolType, array $rawRecords): array
    {
        $records = [];
        $positions = [];
        foreach ($rawRecords as $raw) {
            $time = \is_string($raw['time'] ?? null) ? trim($raw['time']) : '';
            $resourceId = $raw['resourceId'] ?? null;
            $rarity = $raw['qualityLevel'] ?? null;
            if (1 !== preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $time)
                || !(\is_int($resourceId) || (\is_string($resourceId) && ctype_digit($resourceId)))
                || !(\is_int($rarity) || (\is_string($rarity) && ctype_digit($rarity)))
            ) {
                throw new \UnexpectedValueException('The convene history has an unexpected format: import aborted for this banner.');
            }

            $position = $positions[$time] ?? 0;
            $positions[$time] = $position + 1;

            $records[] = new ConveneRecord(
                cardPoolType: $cardPoolType,
                pulledAt: $time,
                groupPosition: $position,
                resourceId: (int) $resourceId,
                resourceType: self::RESOURCE_TYPES[strtolower(trim((string) ($raw['resourceType'] ?? '')))] ?? KurogamesPull::RESOURCE_TYPE_UNKNOWN,
                name: trim((string) ($raw['name'] ?? '')),
                rarity: (int) $rarity,
                source: KurogamesPull::SOURCE_GAME,
            );
        }

        return $records;
    }
}
