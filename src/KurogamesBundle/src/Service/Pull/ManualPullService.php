<?php

namespace App\KurogamesBundle\Service\Pull;

use App\CoreBundle\Doctrine\WallClockDateTimeImmutableType;
use App\GamesBundle\Exception\ManualPullViolationException;
use App\GamesBundle\Exception\PullProfileLockedException;
use App\GamesBundle\Model\Pull\Manual\CreateManualPullRequest;
use App\GamesBundle\Model\Pull\Manual\FillerPlan;
use App\GamesBundle\Model\Pull\Manual\ManualPull;
use App\GamesBundle\Model\Pull\PullOrigin;
use App\GamesBundle\Model\Pull\PullTimelineEntry;
use App\GamesBundle\Service\Pull\ManualPullGuard;
use App\GamesBundle\Service\Pull\PullGapPlanner;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Entity\KurogamesPull;
use App\KurogamesBundle\Repository\KurogamesPullRepository;
use App\KurogamesBundle\Service\Catalog\WwCatalog;
use App\KurogamesBundle\Service\WutheringWavesService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

/**
 * Missing pulls of the convene banners: manual S rows, declared pities and the filler rows that make the
 * declared pities add up (shared rules in GamesBundle ManualPullGuard and PullGapPlanner).
 *
 * System rows never take a real slot: manual and filler rows get a negative group position, one less than the
 * lowest position used at their second. Imported records are always >= 0, so the import identity
 * (type, time, position) never meets them.
 */
class ManualPullService
{
    private const float LOCK_TTL_SECONDS = 60.0;
    private const int NAME_MAX_LENGTH = 128;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly KurogamesPullRepository $pullRepository,
        private readonly KurogamesPullStatsCalculator $statsCalculator,
        private readonly PullGapPlanner $planner,
        private readonly ManualPullGuard $guard,
        private readonly WwCatalog $catalog,
        private readonly WutheringWavesService $gameService,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Items a manual S of the banner can be: the 5-star items of the catalog of the type the banner gives
     * (resonators or weapons), by name. Anything else can still be typed by hand.
     *
     * @return list<array{item_id: string, name: string, item_type: string, item_type_label: string, rarity: int}>
     *
     * @throws BadRequestHttpException when the banner is unknown
     */
    public function getSuggestions(string $bannerKey): array
    {
        $type = WwConveneBanners::getSResourceType(self::getCardPoolType($bannerKey));

        $items = [];
        foreach ($this->catalog->getItems() as $entry) {
            if ($entry->rarity < WwConveneBanners::RARITY_S || $entry->type !== $type || '' === trim($entry->name)) {
                continue;
            }
            $items[] = [
                // The icon resolver matches by item id
                'item_id' => (string) $entry->id,
                'name' => trim($entry->name),
                'item_type' => $entry->type,
                'item_type_label' => KurogamesPullStatsCalculator::getItemTypeLabel($entry->type),
                'rarity' => $entry->rarity,
            ];
        }

        usort($items, static fn (array $a, array $b): int => [mb_strtolower($a['name']), $a['item_id']] <=> [mb_strtolower($b['name']), $b['item_id']]);

        return $items;
    }

    /**
     * Operation B: adds an S that the history does not contain, with its real pity.
     *
     * @throws PullProfileLockedException   when another pull operation holds the profile lock
     * @throws ManualPullViolationException when a shared rule is broken or the item is not a 5-star
     * @throws BadRequestHttpException      when the banner is unknown or the date is invalid
     * @throws NotFoundHttpException        when the anchor is not a pull of this profile
     */
    public function createManualS(KurogamesGameProfile $profile, CreateManualPullRequest $request): KurogamesPull
    {
        $cardPoolType = self::getCardPoolType($request->banner);
        $item = $this->resolveItem($cardPoolType, $request->itemId, $request->name);

        try {
            $pulledAt = WallClockDateTimeImmutableType::fromString($request->pulledAt);
        } catch (\InvalidArgumentException $e) {
            throw new BadRequestHttpException(\sprintf('Invalid pull date "%s": expected %s.', $request->pulledAt, ManualPull::DATE_FORMAT), $e);
        }

        $lock = $this->acquireLock($profile);
        try {
            $rows = $this->pullRepository->findBannerRows($profile, $cardPoolType);
            $entries = $this->statsCalculator->toTimelineEntries($rows);
            if (null !== $request->anchorId) {
                $this->assertAnchorOfProfile($profile, $request->anchorId, $entries);
            }

            $this->guard->assertCanCreate(
                $entries,
                $request->anchorId,
                $pulledAt,
                $request->pity,
                WwConveneBanners::getSMaxPity($cardPoolType),
                null !== $item['id'] ? (string) $item['id'] : null,
                $item['name'],
                $request->allowDuplicate,
                $this->getNow($profile),
            );

            $positions = self::buildMinPositions($rows);
            $pull = $this->createSystemRow($profile, $cardPoolType, $pulledAt, self::allocatePosition($positions, $pulledAt))
                ->setResourceId($item['id'])
                ->setResourceType($item['type'])
                ->setName($item['name'])
                ->setRarity(WwConveneBanners::RARITY_S)
                ->setOrigin(PullOrigin::Manual)
                ->setDeclaredPity($request->pity);
            $this->entityManager->persist($pull);
            $this->entityManager->flush();

            $this->realign($profile, $cardPoolType);

            return $pull;
        } finally {
            $lock->release();
        }
    }

    /**
     * Operation A: declares the real pity of an S (null removes the correction of a recorded S).
     * Declaring the recorded pity of a recorded S stores null: there is nothing to correct.
     *
     * @throws PullProfileLockedException   when another pull operation holds the profile lock
     * @throws ManualPullViolationException when a shared rule is broken
     * @throws NotFoundHttpException        when the pull is not a pull of this profile
     * @throws BadRequestHttpException      when the pull is not an S
     */
    public function declarePity(KurogamesGameProfile $profile, KurogamesPull $pull, ?int $pity): void
    {
        $this->assertPullOfProfile($profile, $pull);
        $cardPoolType = (int) $pull->getCardPoolType();
        $pullId = (int) $pull->getId();

        $lock = $this->acquireLock($profile);
        try {
            $rows = $this->pullRepository->findBannerRows($profile, $cardPoolType);
            $row = self::findRow($rows, $pullId) ?? throw new NotFoundHttpException('Pull not found.');
            if (PullOrigin::Filler === KurogamesPullStatsCalculator::getOrigin($row) || !$this->statsCalculator->isS($row)) {
                throw new BadRequestHttpException('Only the pity of an S pull can be declared.');
            }

            $entries = $this->statsCalculator->toTimelineEntries($rows);
            $this->guard->assertCanDeclare($entries, $pullId, $pity, WwConveneBanners::getSMaxPity($cardPoolType));

            // A manual S always keeps its pity, even when it equals the recorded one
            if (null !== $pity && PullOrigin::Manual !== $pull->getOrigin()) {
                $recordedPity = $this->planner->describe($entries, $this->getNow($profile))['windows'][$pullId]->recordedPity;
                if ($pity === $recordedPity) {
                    $pity = null;
                }
            }

            $pull->setDeclaredPity($pity);
            $this->entityManager->flush();

            $this->realign($profile, $cardPoolType);
        } finally {
            $lock->release();
        }
    }

    /**
     * Deletes a manual S (its fillers follow through the realign step).
     *
     * @throws PullProfileLockedException when another pull operation holds the profile lock
     * @throws NotFoundHttpException      when the pull is not a pull of this profile
     * @throws BadRequestHttpException    when the pull was not added by the user
     */
    public function deleteManual(KurogamesGameProfile $profile, KurogamesPull $pull): void
    {
        $this->assertPullOfProfile($profile, $pull);
        if (PullOrigin::Manual !== $pull->getOrigin()) {
            throw new BadRequestHttpException('Only pulls added manually can be deleted.');
        }
        $cardPoolType = (int) $pull->getCardPoolType();

        $lock = $this->acquireLock($profile);
        try {
            $this->entityManager->remove($pull);
            $this->entityManager->flush();

            $this->realign($profile, $cardPoolType);
        } finally {
            $lock->release();
        }
    }

    /**
     * Brings one banner type to its expected state (manual S merged into the recorded S that arrived later,
     * filler rows matching the declared pities) and flushes. Idempotent.
     *
     * The caller must hold the profile lock (ConveneRecordMerger::getProfileLockKey()).
     *
     * Every filler that is created or moved takes a fresh slot: a negative position below every position used at
     * its target second BEFORE the flush (rows about to be moved or deleted included), and no two changes share a
     * slot. So no statement of the flush can hit the unique identity, whatever order Doctrine runs them in.
     */
    public function realign(KurogamesGameProfile $profile, int $cardPoolType): FillerPlan
    {
        $profile = $this->getProfileReference($profile);

        $rows = $this->pullRepository->findBannerRows($profile, $cardPoolType);
        $plan = $this->planner->plan($this->statsCalculator->toTimelineEntries($rows));
        if ($plan->isEmpty()) {
            return $plan;
        }

        $pulls = $this->loadPulls($profile, [
            ...array_keys($plan->declaredPityUpdates),
            ...array_keys($plan->merges),
            ...array_values($plan->merges),
            ...array_keys($plan->fillerMoves),
            ...$plan->fillerDeletes,
        ]);
        $positions = self::buildMinPositions($rows);

        foreach ($plan->declaredPityUpdates as $id => $declaredPity) {
            ($pulls[$id] ?? null)?->setDeclaredPity($declaredPity);
        }
        foreach ($plan->merges as $id => $recordedId) {
            if (!isset($pulls[$id])) {
                continue;
            }
            // The recorded S inherits the rate-up flag of the manual S unless its own source gave one
            if (isset($pulls[$recordedId]) && null === $pulls[$recordedId]->isUp()) {
                $pulls[$recordedId]->setIsUp($pulls[$id]->isUp());
            }
            $this->entityManager->remove($pulls[$id]);
        }
        foreach ($plan->fillerMoves as $id => $pulledAt) {
            ($pulls[$id] ?? null)?->setPulledAt($pulledAt)->setGroupPosition(self::allocatePosition($positions, $pulledAt));
        }
        foreach ($plan->fillerDeletes as $id) {
            if (isset($pulls[$id])) {
                $this->entityManager->remove($pulls[$id]);
            }
        }
        foreach ($plan->fillerCreates as $slot) {
            $this->entityManager->persist(
                $this->createSystemRow($profile, $cardPoolType, $slot->pulledAt, self::allocatePosition($positions, $slot->pulledAt))
                    ->setResourceId(null)
                    ->setResourceType(KurogamesPull::RESOURCE_TYPE_UNKNOWN)
                    ->setName(ManualPull::FILLER_NAME)
                    ->setRarity(ManualPull::FILLER_RARITY)
                    ->setOrigin(PullOrigin::Filler)
            );
        }

        $this->entityManager->flush();

        return $plan;
    }

    /**
     * Next free negative group position at a second: one less than the lowest position used there, -1 when only
     * recorded rows (>= 0) or none use it.
     *
     * @param array<string, int> $minPositions Lowest position per "Y-m-d H:i:s" second, updated in place
     */
    public static function allocatePosition(array &$minPositions, \DateTimeImmutable $pulledAt): int
    {
        $second = $pulledAt->format(ManualPull::DATE_FORMAT);
        $position = min(0, $minPositions[$second] ?? 0) - 1;
        $minPositions[$second] = $position;

        return $position;
    }

    /**
     * @throws BadRequestHttpException when the banner key is not a card pool type
     */
    public static function getCardPoolType(string $bannerKey): int
    {
        return WwConveneBanners::typeOfKey($bannerKey) ?? throw new BadRequestHttpException(\sprintf('Unknown banner "%s".', $bannerKey));
    }

    /**
     * The item of a manual S: a 5-star of the catalog when its id is known there, else free text with the
     * resource type the banner implies (the id is kept when it is numeric, so the icon can still be resolved).
     *
     * @return array{id: ?int, name: string, type: string}
     */
    private function resolveItem(int $cardPoolType, ?string $itemId, string $requestName): array
    {
        $itemId = null !== $itemId ? trim($itemId) : '';
        $id = ctype_digit($itemId) && \strlen($itemId) <= 9 ? (int) $itemId : null;
        if ('' !== $itemId && null === $id) {
            throw new ManualPullViolationException(ManualPullViolationException::INVALID_ITEM, 'Choose an item from the list or type its name.');
        }

        $entry = null !== $id ? $this->catalog->getItem($id) : null;
        if (null !== $entry) {
            if ($entry->rarity < WwConveneBanners::RARITY_S) {
                throw new ManualPullViolationException(ManualPullViolationException::INVALID_ITEM, 'Choose a 5-star item.');
            }
            $name = '' !== trim($entry->name) ? trim($entry->name) : trim($requestName);

            return ['id' => $entry->id, 'name' => mb_substr($name, 0, self::NAME_MAX_LENGTH), 'type' => $entry->type];
        }

        return [
            'id' => $id,
            'name' => mb_substr(trim($requestName), 0, self::NAME_MAX_LENGTH),
            'type' => WwConveneBanners::getSResourceType($cardPoolType),
        ];
    }

    /**
     * Fields shared by manual and filler rows.
     */
    private function createSystemRow(KurogamesGameProfile $profile, int $cardPoolType, \DateTimeImmutable $pulledAt, int $groupPosition): KurogamesPull
    {
        return (new KurogamesPull())
            ->setGameProfile($profile)
            ->setCardPoolType($cardPoolType)
            ->setPulledAt($pulledAt)
            ->setGroupPosition($groupPosition)
            ->setSource(KurogamesPull::SOURCE_MANUAL);
    }

    /**
     * Lowest group position used at each second of the banner, rows of every origin included.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, int>
     */
    private static function buildMinPositions(array $rows): array
    {
        $positions = [];
        foreach ($rows as $row) {
            $second = $row['pulledAt'] instanceof \DateTimeInterface
                ? $row['pulledAt']->format(ManualPull::DATE_FORMAT)
                : (string) $row['pulledAt'];
            $positions[$second] = min($positions[$second] ?? 0, (int) $row['groupPosition']);
        }

        return $positions;
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, KurogamesPull>
     */
    private function loadPulls(KurogamesGameProfile $profile, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        $pulls = [];
        foreach ($this->pullRepository->findBy(['gameProfile' => $profile, 'id' => array_values(array_unique($ids))]) as $pull) {
            $pulls[(int) $pull->getId()] = $pull;
        }

        return $pulls;
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, mixed>|null
     */
    private static function findRow(array $rows, int $id): ?array
    {
        foreach ($rows as $row) {
            if ((int) $row['id'] === $id) {
                return $row;
            }
        }

        return null;
    }

    /**
     * The anchor must be a pull of this profile; a pull of another banner is left to the guard (invalid_anchor).
     *
     * @param list<PullTimelineEntry> $entries
     */
    private function assertAnchorOfProfile(KurogamesGameProfile $profile, int $anchorId, array $entries): void
    {
        foreach ($entries as $entry) {
            if ($entry->id === $anchorId) {
                return;
            }
        }

        if (null === $this->pullRepository->findOneBy(['id' => $anchorId, 'gameProfile' => $profile])) {
            throw new NotFoundHttpException(\sprintf('Pull #%d not found.', $anchorId));
        }
    }

    private function assertPullOfProfile(KurogamesGameProfile $profile, KurogamesPull $pull): void
    {
        if ($pull->getGameProfile()?->getId() !== $profile->getId()) {
            throw new NotFoundHttpException('Pull not found.');
        }
    }

    private function acquireLock(KurogamesGameProfile $profile): SharedLockInterface
    {
        $profileId = (int) $profile->getId();
        $lock = $this->lockFactory->createLock(ConveneRecordMerger::getProfileLockKey($profileId), self::LOCK_TTL_SECONDS);
        if (!$lock->acquire(false)) {
            throw new PullProfileLockedException(\sprintf('Another pull operation is running for profile #%d. Try again in a moment.', $profileId));
        }

        return $lock;
    }

    /**
     * Current time of the profile's server in the wall-clock convention of the stored rows (the default timezone
     * when the region of the profile is unknown).
     */
    private function getNow(KurogamesGameProfile $profile): \DateTimeImmutable
    {
        $timezone = WwConveneBanners::findServerTimezone($this->gameService, $profile);

        return WallClockDateTimeImmutableType::fromDateTime(null !== $timezone ? $this->clock->now()->setTimezone($timezone) : $this->clock->now());
    }

    /**
     * Managed profile for the new rows.
     */
    private function getProfileReference(KurogamesGameProfile $profile): KurogamesGameProfile
    {
        if ($this->entityManager->contains($profile)) {
            return $profile;
        }

        /** @var KurogamesGameProfile $reference */
        $reference = $this->entityManager->getReference(KurogamesGameProfile::class, (int) $profile->getId());

        return $reference;
    }
}
