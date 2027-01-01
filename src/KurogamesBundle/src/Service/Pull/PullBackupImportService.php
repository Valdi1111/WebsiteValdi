<?php

namespace App\KurogamesBundle\Service\Pull;

use App\GamesBundle\Exception\PullImportFailedException;
use App\GamesBundle\Exception\PullProfileLockedException;
use App\GamesBundle\Model\Pull\PullImportProgress;
use App\GamesBundle\Model\Pull\PullImportSummary;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Model\Pull\ConveneRecord;
use App\GamesBundle\Model\Pull\PullFileInspection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\Exception\ORMException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Lock\LockFactory;

/**
 * Imports the records of a backup file (e.g. a wuwatracker export) into a game profile, one banner type after the
 * other, with the merge rules of ConveneRecordMerger (insert-only, a conflict aborts its banner before any write).
 */
class PullBackupImportService
{
    private const float LOCK_TTL_SECONDS = 300.0;
    private const int MAX_WARNINGS = 50;

    public function __construct(
        private readonly PullBackupImporterManager $importerManager,
        private readonly ConveneRecordMerger $merger,
        private readonly LockFactory $lockFactory,
        #[Target('kurogames.ww')]
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Initial per-banner progress of an inspected upload, keyed by banner (shape used by the shared progress
     * banner). It takes the inspection rather than the file, so the file is not read a second time for it.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function buildBannerProgress(PullFileInspection $inspection): array
    {
        $banners = [];
        foreach ($inspection->banners as $bannerKey => $banner) {
            $banners[(string) $bannerKey] = [
                'gacha_type' => (string) $bannerKey,
                'name' => $banner['name'],
                'status' => 'queued',
                'total' => $banner['count'],
                'processed' => 0,
                'imported' => 0,
                'updated' => 0,
                'skipped' => 0,
                'error' => null,
            ];
        }

        return $banners;
    }

    /**
     * @param (callable(PullImportProgress): void)|null $onProgress
     *
     * @throws PullProfileLockedException when another pull operation holds the profile lock
     * @throws \InvalidArgumentException  when the importer is unknown or the file is not importable
     * @throws PullImportFailedException  when every banner failed (its message is made of the banner errors)
     */
    public function import(KurogamesGameProfile $profile, string $importerKey, string $filePath, ?callable $onProgress = null): PullImportSummary
    {
        $profileId = (int) $profile->getId();
        $importer = $this->importerManager->getByKey($importerKey)
            ?? throw new \InvalidArgumentException(\sprintf('Unknown pull backup importer "%s".', $importerKey));

        $lock = $this->lockFactory->createLock(ConveneRecordMerger::getProfileLockKey($profileId), self::LOCK_TTL_SECONDS);
        if (!$lock->acquire(false)) {
            throw new PullProfileLockedException(\sprintf('Another pull operation (import or manual edit) is running for profile #%d.', $profileId));
        }

        try {
            $banners = self::buildBannerProgress($importer->inspect($filePath));
            $state = ['total' => array_sum(array_column($banners, 'total')), 'processed' => 0, 'imported' => 0, 'skipped' => 0, 'warnings' => []];
            $report = static function (string $phase) use (&$banners, &$state, $onProgress): void {
                if (null !== $onProgress) {
                    $onProgress(new PullImportProgress($phase, $state['total'], $state['processed'], $state['imported'], $state['skipped'], $state['warnings'], 0, $banners));
                }
            };

            /** @var array<int, list<ConveneRecord>> $recordsByType */
            $recordsByType = [];
            foreach ($importer->parse($profile, $filePath) as $record) {
                $recordsByType[$record->cardPoolType][] = $record;
            }
            ksort($recordsByType);

            $databaseFailure = null;
            foreach ($recordsByType as $cardPoolType => $records) {
                $bannerKey = (string) $cardPoolType;
                $count = \count($records);
                $banners[$bannerKey] ??= ['gacha_type' => $bannerKey, 'name' => WwConveneBanners::getName($cardPoolType), 'status' => 'queued', 'total' => $count, 'processed' => 0, 'imported' => 0, 'updated' => 0, 'skipped' => 0, 'error' => null];

                if (null !== $databaseFailure) {
                    $this->failBanner($banners, $state, $bannerKey, $count, $databaseFailure);
                    continue;
                }

                $banners[$bannerKey]['status'] = 'running';
                $report('importing');

                try {
                    $result = $this->merger->merge($profile, $cardPoolType, $records, static function () use ($lock): void {
                        $lock->refresh(self::LOCK_TTL_SECONDS);
                    });

                    $banners[$bannerKey] = ['status' => 'completed', 'processed' => $count, 'imported' => $result->imported, 'skipped' => $result->skipped] + $banners[$bannerKey];
                    $state['processed'] += $count;
                    $state['imported'] += $result->imported;
                    $state['skipped'] += $result->skipped;
                    foreach ($result->warnings as $warning) {
                        if (\count($state['warnings']) < self::MAX_WARNINGS) {
                            $state['warnings'][] = $warning;
                        }
                    }
                } catch (\UnexpectedValueException $e) {
                    $this->failBanner($banners, $state, $bannerKey, $count, $e->getMessage());
                } catch (DbalException|ORMException $e) {
                    // The EntityManager is closed after a failed flush: the remaining banners cannot be written
                    $databaseFailure = 'Database error during import.';
                    $this->logger->error('Pull import: database error.', ['profile_id' => $profileId, 'exception' => $e]);
                    $this->failBanner($banners, $state, $bannerKey, $count, $databaseFailure);
                }
                $lock->refresh(self::LOCK_TTL_SECONDS);
                $report('importing');
            }

            if ([] !== $banners && [] === array_filter($banners, static fn (array $banner): bool => 'completed' === $banner['status'])) {
                $report('failed');

                throw new PullImportFailedException(implode(' | ', array_unique(array_filter(array_column($banners, 'error')))) ?: 'The import failed.');
            }

            return new PullImportSummary(
                importerKey: $importer::getKey(),
                importerLabel: $importer->getLabel(),
                total: $state['total'],
                imported: $state['imported'],
                skipped: $state['skipped'],
                warnings: $state['warnings'],
                banners: $banners,
            );
        } finally {
            $lock->release();
        }
    }

    /**
     * @param array<string, array<string, mixed>> $banners
     * @param array<string, mixed>                $state
     */
    private function failBanner(array &$banners, array &$state, string $bannerKey, int $count, string $error): void
    {
        $banners[$bannerKey]['status'] = 'failed';
        $banners[$bannerKey]['error'] = $error;
        $state['processed'] += $count;
        if (\count($state['warnings']) < self::MAX_WARNINGS) {
            $state['warnings'][] = \sprintf('%s: %s', $banners[$bannerKey]['name'] ?? $bannerKey, $error);
        }
    }
}
