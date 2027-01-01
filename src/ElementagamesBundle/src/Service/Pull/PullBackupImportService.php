<?php

namespace App\ElementagamesBundle\Service\Pull;

use App\CoreBundle\Doctrine\WallClockDateTimeImmutableType;
use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Entity\ElementagamesPull;
use App\ElementagamesBundle\Model\Pull\ImportedPullBanner;
use App\ElementagamesBundle\Model\Pull\ImportedPullRecord;
use App\ElementagamesBundle\Model\Pull\PullBackupImporterInterface;
use App\ElementagamesBundle\Repository\ElementagamesPullRepository;
use App\ElementagamesBundle\Service\SilverPalaceService;
use App\GamesBundle\Exception\PullImportFailedException;
use App\GamesBundle\Exception\PullProfileLockedException;
use App\GamesBundle\Model\Pull\PullImportProgress;
use App\GamesBundle\Model\Pull\PullImportSummary;
use App\GamesBundle\Model\Pull\PullOrigin;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\ORMException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

/**
 * Merges the banners of an export file into the stored history of a game profile, banner (pool id) by banner.
 *
 * Identity is (pool id, server time, position in the second). For each banner:
 * - a record whose identity is not stored is inserted;
 * - a stored row of the same identity is rewritten when its content (item, type, level, banner name) differs: the
 *   file wins; with the same content nothing is written at all, so importing the same file again changes nothing;
 * - the file is the whole truth for the period it covers: stored recorded rows the file lacks are deleted when they
 *   are newer than its oldest second and not newer than its newest record. The oldest second is never cleaned (the
 *   game's ~6-month window can cut a 10-pull there, leaving only its most recent records), stored rows older than the
 *   file or newer than it (an old export imported after a newer one) are kept;
 * - nothing is deleted for a banner the exporter did not finish downloading (last_download_complete false, or a count
 *   that does not match its records) or holding records that could not be read: their slots are unknown.
 *
 * Counts follow the shared summary: imported (inserted), updated, skipped (unchanged + unreadable records). Each banner
 * of the progress also tells "unchanged", "malformed" and "removed".
 */
class PullBackupImportService
{
    private const int BATCH_SIZE = 250;
    private const float LOCK_TTL_SECONDS = 300.0;
    private const int MAX_WARNINGS = 50;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ElementagamesPullRepository $pullRepository,
        private readonly PullBackupImporterManager $importerManager,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
        #[Target('elementagames')]
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getProfileLockKey(int $profileId): string
    {
        return 'elementagames_profile_pulls_' . $profileId;
    }

    /**
     * Initial per-banner progress of an upload, keyed by pool id (shape used by the shared progress banner).
     *
     * @param list<string> $filePaths
     * @return array<string, array<string, mixed>>
     */
    public function buildBannerProgress(PullBackupImporterInterface $importer, array $filePaths): array
    {
        $banners = [];
        foreach ($filePaths as $filePath) {
            foreach ($importer->inspect($filePath)->banners as $poolId => $banner) {
                $banners[(string) $poolId] = self::bannerProgress((string) $poolId, $banner['name'], $banner['count']);
            }
        }

        return $banners;
    }

    /**
     * @param list<string>                              $filePaths
     * @param (callable(PullImportProgress): void)|null $onProgress
     *
     * @throws PullProfileLockedException when another import is running for the profile
     * @throws PullImportFailedException  when every banner failed
     */
    public function import(ElementagamesGameProfile $profile, string $importerKey, array $filePaths, ?callable $onProgress = null): PullImportSummary
    {
        $profileId = (int) $profile->getId();
        $importer = $this->importerManager->getByKey($importerKey)
            ?? throw new \InvalidArgumentException(sprintf('Unknown pull backup importer "%s".', $importerKey));

        $lock = $this->lockFactory->createLock(self::getProfileLockKey($profileId), self::LOCK_TTL_SECONDS);
        if (!$lock->acquire()) {
            throw new PullProfileLockedException(sprintf('Another pull import is running for profile #%d.', $profileId));
        }

        try {
            return $this->importFiles($profile, $importer, $filePaths, $lock, $onProgress);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param list<string> $filePaths
     */
    private function importFiles(
        ElementagamesGameProfile $profile,
        PullBackupImporterInterface $importer,
        array $filePaths,
        SharedLockInterface $lock,
        ?callable $onProgress,
    ): PullImportSummary {
        $profileId = (int) $profile->getId();
        $banners = $this->buildBannerProgress($importer, $filePaths);
        $state = ['total' => array_sum(array_column($banners, 'total')), 'processed' => 0, 'imported' => 0, 'updated' => 0, 'skipped' => 0, 'warnings' => []];
        $databaseFailure = null;

        $report = function (string $phase) use (&$banners, &$state, $onProgress): void {
            if ($onProgress !== null) {
                $onProgress(new PullImportProgress($phase, $state['total'], $state['processed'], $state['imported'], $state['skipped'], $state['warnings'], $state['updated'], $banners));
            }
        };

        foreach ($filePaths as $filePath) {
            $fileBanners = array_map('strval', array_keys($this->buildBannerProgress($importer, [$filePath])));

            if ($databaseFailure !== null) {
                $this->failBanners($banners, $state, $fileBanners, $databaseFailure);
                continue;
            }

            try {
                $parsedBanners = $importer->parse($this->getProfileReference($profile, $profileId), $filePath);
            } catch (\InvalidArgumentException $e) {
                $this->failBanners($banners, $state, $fileBanners, $e->getMessage());
                $report('importing');
                continue;
            }

            foreach ($parsedBanners as $banner) {
                $poolId = $banner->poolId;
                $banners[$poolId] ??= self::bannerProgress($poolId, $banner->name, $banner->total);

                if ($databaseFailure !== null) {
                    $this->failBanners($banners, $state, [$poolId], $databaseFailure);
                    continue;
                }
                if ($banner->error !== null) {
                    $this->failBanners($banners, $state, [$poolId], $banner->error);
                    $report('importing');
                    continue;
                }

                $banners[$poolId]['status'] = 'running';
                $report('importing');
                foreach ($banner->warnings as $warning) {
                    $this->addWarning($state, $warning);
                }

                try {
                    $this->importBanner($profile, $profileId, $banner, $banners, $state, $lock, $report);
                    $banners[$poolId]['status'] = 'completed';
                } catch (DbalException|ORMException $e) {
                    // The EntityManager is closed after a failed flush: nothing else can be written
                    $databaseFailure = 'Database error during import.';
                    $this->logger->error('Pull import: database error.', ['profile_id' => $profileId, 'exception' => $e]);
                    $this->failBanners($banners, $state, [$poolId], $databaseFailure);
                }
                $report('importing');
            }
        }

        $completed = array_filter($banners, static fn (array $banner): bool => $banner['status'] === 'completed');
        if ($completed === []) {
            $report('failed');

            throw new PullImportFailedException(implode(' | ', array_unique(array_filter(array_column($banners, 'error')))) ?: 'The file could not be imported.');
        }

        return new PullImportSummary(
            importerKey: $importer::getKey(),
            importerLabel: $importer->getLabel(),
            total: $state['total'],
            imported: $state['imported'],
            skipped: $state['skipped'],
            warnings: $state['warnings'],
            dryRun: false,
            updated: $state['updated'],
            banners: $banners,
        );
    }

    /**
     * @param array<string, array<string, mixed>> $banners
     * @param array<string, mixed>                $state
     */
    private function importBanner(
        ElementagamesGameProfile $profile,
        int $profileId,
        ImportedPullBanner $banner,
        array &$banners,
        array &$state,
        SharedLockInterface $lock,
        callable $report,
    ): void {
        $poolId = $banner->poolId;
        $stored = $this->pullRepository->findIdentityMap($this->getProfileReference($profile, $profileId), $poolId);
        $now = $this->clock->now();
        $fileKeys = [];
        $pending = 0;

        foreach ($banner->records as $record) {
            $key = $record->getIdentityKey();
            $fileKeys[$key] = true;
            $row = $stored[$key] ?? null;

            if ($row === null) {
                $pull = (new ElementagamesPull())
                    ->setGameProfile($this->getProfileReference($profile, $profileId))
                    ->setOrigin(PullOrigin::Recorded);
                $this->applyRecord($pull, $record, $now);
                $this->entityManager->persist($pull);
                $this->count($banners, $state, $poolId, 'imported');
                $pending++;
            } elseif ($row['fingerprint'] !== $record->getFingerprint()) {
                $pull = $this->entityManager->find(ElementagamesPull::class, $row['id']);
                if ($pull !== null) {
                    $this->applyRecord($pull, $record, $now);
                    $pending++;
                }
                $this->count($banners, $state, $poolId, 'updated');
            } else {
                $this->count($banners, $state, $poolId, 'unchanged');
            }

            if ($pending >= self::BATCH_SIZE) {
                $this->flushBatch();
                $pending = 0;
                $lock->refresh(self::LOCK_TTL_SECONDS);
                $report('importing');
            }
        }

        for ($i = 0; $i < $banner->malformed; $i++) {
            $this->count($banners, $state, $poolId, 'malformed');
        }

        $this->flushBatch();

        $moved = $this->removeUnknownDuplicates($profile, $profileId, $banner);
        if ($moved > 0) {
            $this->addWarning($state, sprintf(
                '%s: %d pull(s) stored earlier under the unknown banner are this banner\'s, and now stored only here.',
                $banner->name,
                $moved,
            ));
        }

        if ($banner->isAuthoritative() && $banner->records !== []) {
            $removed = $this->removeMissingRows($banner, $stored, $fileKeys);
            if ($removed > 0) {
                $banners[$poolId]['removed'] = $removed;
                $this->addWarning($state, sprintf(
                    '%s: %d stored pull(s) missing from the file between %s and %s were removed (the file is the full history of that period).',
                    $banner->name,
                    $removed,
                    self::oldestDate($banner),
                    self::newestDate($banner),
                ));
            }
        }

        $lock->refresh(self::LOCK_TTL_SECONDS);
    }

    /**
     * Deletes the rows of the "unknown" pool that are records of this banner (same second, same position, same item):
     * an earlier export could not tell their banner, and this one stores them under their real pool.
     */
    private function removeUnknownDuplicates(ElementagamesGameProfile $profile, int $profileId, ImportedPullBanner $banner): int
    {
        if ($banner->poolId === SilverPalaceService::POOL_UNKNOWN || $banner->records === []) {
            return 0;
        }
        $unknown = $this->pullRepository->findIdentityMap($this->getProfileReference($profile, $profileId), SilverPalaceService::POOL_UNKNOWN);
        if ($unknown === []) {
            return 0;
        }

        $ids = [];
        foreach ($banner->records as $record) {
            $row = $unknown[$record->getIdentityKey()] ?? null;
            if ($row !== null && $row['origin'] === PullOrigin::Recorded && $row['fingerprint'] === $record->getFingerprint()) {
                $ids[] = $row['id'];
            }
        }

        $removed = 0;
        foreach (array_chunk($ids, self::BATCH_SIZE) as $chunk) {
            $removed += $this->pullRepository->deleteByIds($chunk);
        }

        return $removed;
    }

    /**
     * Deletes the stored recorded rows of the period of a complete banner that the file does not hold: strictly after
     * its oldest second (which may be cut) and up to its newest record.
     *
     * @param array<string, array{id: int, fingerprint: string, pulledAt: string, origin: PullOrigin}> $stored
     * @param array<string, true>                                                                     $fileKeys
     */
    private function removeMissingRows(ImportedPullBanner $banner, array $stored, array $fileKeys): int
    {
        $oldest = self::oldestDate($banner);
        $newest = self::newestDate($banner);

        $ids = [];
        foreach ($stored as $key => $row) {
            if (isset($fileKeys[$key]) || $row['origin'] !== PullOrigin::Recorded) {
                continue;
            }
            // Fixed-width "Y-m-d H:i:s" strings compare chronologically
            if (strcmp($row['pulledAt'], $oldest) > 0 && strcmp($row['pulledAt'], $newest) <= 0) {
                $ids[] = $row['id'];
            }
        }

        $removed = 0;
        foreach (array_chunk($ids, self::BATCH_SIZE) as $chunk) {
            $removed += $this->pullRepository->deleteByIds($chunk);
        }

        return $removed;
    }

    private function applyRecord(ElementagamesPull $pull, ImportedPullRecord $record, \DateTimeImmutable $now): void
    {
        $pull
            ->setPoolId($record->poolId)
            ->setBannerName($record->bannerName)
            ->setPulledAt(WallClockDateTimeImmutableType::fromString($record->pulledAt))
            ->setGroupPosition($record->groupPosition)
            ->setItemName($record->itemName)
            ->setItemType($record->itemType)
            ->setLevel($record->level)
            ->setRarity($record->rarity)
            ->setIsUp($record->isUp)
            ->setExporterVersion($record->exporterVersion)
            ->setRawPayload($record->rawPayload)
            ->setImportedAt($now);
    }

    private static function oldestDate(ImportedPullBanner $banner): string
    {
        return min(array_map(static fn (ImportedPullRecord $record): string => $record->pulledAt, $banner->records));
    }

    private static function newestDate(ImportedPullBanner $banner): string
    {
        return max(array_map(static fn (ImportedPullRecord $record): string => $record->pulledAt, $banner->records));
    }

    /**
     * @return array<string, mixed>
     */
    private static function bannerProgress(string $poolId, string $name, int $total): array
    {
        return [
            'gacha_type' => $poolId,
            'name' => $name,
            'status' => 'queued',
            'total' => $total,
            'processed' => 0,
            'imported' => 0,
            'updated' => 0,
            // Shared counter: unchanged + malformed
            'skipped' => 0,
            'unchanged' => 0,
            'malformed' => 0,
            'removed' => 0,
            'error' => null,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $banners
     * @param array<string, mixed>                $state
     * @param list<string>                        $poolIds
     */
    private function failBanners(array &$banners, array &$state, array $poolIds, string $error): void
    {
        foreach ($poolIds as $poolId) {
            $remaining = max(0, (int) ($banners[$poolId]['total'] ?? 0) - (int) ($banners[$poolId]['processed'] ?? 0));
            $banners[$poolId]['status'] = 'failed';
            $banners[$poolId]['error'] = $error;
            $banners[$poolId]['processed'] = ($banners[$poolId]['processed'] ?? 0) + $remaining;
            $state['processed'] += $remaining;
            $this->addWarning($state, sprintf('%s: %s', $banners[$poolId]['name'] ?? $poolId, $error));
        }
    }

    /**
     * @param array<string, array<string, mixed>> $banners
     * @param array<string, mixed>                $state
     * @param 'imported'|'updated'|'unchanged'|'malformed' $outcome
     */
    private function count(array &$banners, array &$state, string $poolId, string $outcome): void
    {
        $banners[$poolId][$outcome]++;
        $banners[$poolId]['processed']++;
        $state['processed']++;

        if ($outcome === 'unchanged' || $outcome === 'malformed') {
            $banners[$poolId]['skipped']++;
            $state['skipped']++;
        } else {
            $state[$outcome]++;
        }
    }

    /**
     * @param array<string, mixed> $state
     */
    private function addWarning(array &$state, string $warning): void
    {
        if (count($state['warnings']) < self::MAX_WARNINGS && !in_array($warning, $state['warnings'], true)) {
            $state['warnings'][] = $warning;
        }
    }

    private function flushBatch(): void
    {
        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    /**
     * Managed reference to the profile (the EntityManager is cleared between batches).
     */
    private function getProfileReference(ElementagamesGameProfile $profile, int $profileId): ElementagamesGameProfile
    {
        if ($this->entityManager->contains($profile)) {
            return $profile;
        }

        /** @var ElementagamesGameProfile $reference */
        $reference = $this->entityManager->getReference(ElementagamesGameProfile::class, $profileId);

        return $reference;
    }
}
