<?php

namespace App\KurogamesBundle\Service\Pull;

use App\CoreBundle\Doctrine\WallClockDateTimeImmutableType;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Entity\KurogamesPull;
use App\KurogamesBundle\Model\Pull\ConveneMergeResult;
use App\KurogamesBundle\Model\Pull\ConveneRecord;
use App\KurogamesBundle\Repository\KurogamesPullRepository;
use App\KurogamesBundle\Service\Catalog\WwCatalog;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Merges the convene records of ONE banner type into a game profile, whatever their source (convene record API or
 * backup file), then realigns the banner (manual S rows and fillers of the missing pulls feature).
 *
 * Identity is (profile, card pool type, time, position in the second), position 0 being the most recent record of
 * the second. Records are insert-only:
 * - an identity not stored yet is inserted;
 * - an identity already stored with the same resource id is skipped;
 * - an identity already stored with another resource id aborts the banner before anything is written.
 *
 * At the old edge of the 6-month window of the API the oldest second can come back with fewer records than the
 * ones stored (a 10-pull cut by the window): the positions of that second cannot be trusted, so it is left out
 * and never raises a conflict. Only the oldest second of the incoming records gets this treatment.
 *
 * Manual and filler rows have negative positions: records (always >= 0) never meet them on their identity.
 *
 * The caller must hold the profile lock (getProfileLockKey()).
 */
class ConveneRecordMerger
{
    private const int BATCH_SIZE = 250;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly KurogamesPullRepository $pullRepository,
        private readonly ManualPullService $manualPullService,
        private readonly WwCatalog $catalog,
    ) {
    }

    public static function getProfileLockKey(int $profileId): string
    {
        return 'kurogames_profile_pulls_'.$profileId;
    }

    /**
     * @param list<ConveneRecord>                   $records Records of the banner type, in any order
     * @param (callable(int, int): void)|null       $onBatch Called after each flushed batch with the records
     *                                                       imported and skipped so far (lock refresh, progress)
     *
     * @throws \UnexpectedValueException when a stored identity holds another item, or the records repeat an identity:
     *                                   nothing is written
     */
    public function merge(KurogamesGameProfile $profile, int $cardPoolType, array $records, ?callable $onBatch = null): ConveneMergeResult
    {
        $existing = $this->pullRepository->findIdentityMap($profile, $cardPoolType);
        $warnings = [];
        $skipped = 0;

        $seen = [];
        foreach ($records as $record) {
            if ($record->cardPoolType !== $cardPoolType || $record->groupPosition < 0) {
                throw new \UnexpectedValueException('Unexpected record in the convene history: import aborted for this banner.');
            }
            if (isset($seen[$record->getIdentityKey()])) {
                throw new \UnexpectedValueException(\sprintf('The convene history holds the record at %s (#%d) twice: import aborted for this banner.', $record->pulledAt, $record->groupPosition));
            }
            $seen[$record->getIdentityKey()] = true;
        }

        [$records, $edgeSkipped] = self::dropShortOldestSecond($records, $existing);
        $skipped += $edgeSkipped;

        // Identity conflicts are checked before writing anything, so a banner is never half imported
        foreach ($records as $record) {
            $stored = $existing[$record->getIdentityKey()] ?? null;
            if (null !== $stored && $stored['resourceId'] !== $record->resourceId) {
                throw new \UnexpectedValueException(\sprintf(
                    'The record at %s (#%d) is item %d in the imported history but item %s in the stored one: import aborted for this banner.',
                    $record->pulledAt,
                    $record->groupPosition,
                    $record->resourceId,
                    $stored['resourceId'] ?? 'unknown',
                ));
            }
        }

        $gapWarning = self::findGapWarning($cardPoolType, $records, $existing);
        if (null !== $gapWarning) {
            $warnings[] = $gapWarning;
        }

        $imported = 0;
        $pending = 0;
        foreach ($records as $record) {
            if (isset($existing[$record->getIdentityKey()])) {
                ++$skipped;
                continue;
            }

            $this->entityManager->persist($this->createPull($profile, $record));
            ++$imported;
            if (++$pending >= self::BATCH_SIZE) {
                $this->entityManager->flush();
                $pending = 0;
                if (null !== $onBatch) {
                    $onBatch($imported, $skipped);
                }
            }
        }
        if ($pending > 0) {
            $this->entityManager->flush();
        }

        foreach ($this->manualPullService->realign($profile, $cardPoolType)->warnings as $warning) {
            $warnings[] = $warning;
        }

        return new ConveneMergeResult($imported, $skipped, $warnings);
    }

    /**
     * Leaves out the oldest second of the records when it holds fewer records than the ones stored for it.
     *
     * @param list<ConveneRecord>                           $records
     * @param array<string, array{id: int, resourceId: ?int}> $existing
     *
     * @return array{0: list<ConveneRecord>, 1: int} the records kept and the number left out
     */
    private static function dropShortOldestSecond(array $records, array $existing): array
    {
        if ([] === $records) {
            return [$records, 0];
        }

        // The fixed-width "Y-m-d H:i:s" strings sort chronologically
        $oldestSecond = min(array_map(static fn (ConveneRecord $record): string => $record->pulledAt, $records));
        $incoming = \count(array_filter($records, static fn (ConveneRecord $record): bool => $record->pulledAt === $oldestSecond));

        // Only recorded rows: manual and filler rows sit at negative positions of the same seconds
        $stored = 0;
        while (isset($existing[KurogamesPullRepository::buildIdentityKey($oldestSecond, $stored)])) {
            ++$stored;
        }
        if ($stored <= $incoming) {
            return [$records, 0];
        }

        return [
            array_values(array_filter($records, static fn (ConveneRecord $record): bool => $record->pulledAt !== $oldestSecond)),
            $incoming,
        ];
    }

    /**
     * The imported history starts after the newest stored record: pulls made in between may be lost for good
     * (the API only returns the last six months).
     *
     * @param list<ConveneRecord>                           $records
     * @param array<string, array{id: int, resourceId: ?int}> $existing
     */
    private static function findGapWarning(int $cardPoolType, array $records, array $existing): ?string
    {
        if ([] === $records) {
            return null;
        }

        $newestStored = null;
        foreach (array_keys($existing) as $key) {
            [$second, $position] = explode('|', (string) $key);
            if ((int) $position >= 0 && (null === $newestStored || $second > $newestStored)) {
                $newestStored = $second;
            }
        }
        $oldestIncoming = min(array_map(static fn (ConveneRecord $record): string => $record->pulledAt, $records));

        return null !== $newestStored && $oldestIncoming > $newestStored
            ? \sprintf('Possible gap in the %s history between %s and %s: the imported history starts after the last stored record.', WwConveneBanners::getName($cardPoolType), $newestStored, $oldestIncoming)
            : null;
    }

    /**
     * Name, rarity and type come from the catalog when it knows the item, else from the record.
     */
    private function createPull(KurogamesGameProfile $profile, ConveneRecord $record): KurogamesPull
    {
        $item = $this->catalog->getItem($record->resourceId);

        return (new KurogamesPull())
            ->setGameProfile($profile)
            ->setCardPoolType($record->cardPoolType)
            ->setPulledAt(WallClockDateTimeImmutableType::fromString($record->pulledAt))
            ->setGroupPosition($record->groupPosition)
            ->setResourceId($record->resourceId)
            ->setResourceType($item?->type ?? $record->resourceType)
            ->setName(mb_substr('' !== trim((string) $item?->name) ? trim($item->name) : $record->name, 0, 128))
            ->setRarity($item?->rarity ?? $record->rarity)
            ->setSource($record->source);
    }
}
