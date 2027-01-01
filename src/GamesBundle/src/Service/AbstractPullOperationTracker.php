<?php

namespace App\GamesBundle\Service;

use App\CoreBundle\Exception\UserFacingHttpExceptionInterface;
use App\GamesBundle\Exception\PullImportFailedException;
use App\GamesBundle\Model\Pull\PullImportProgress;
use App\GamesBundle\Model\Pull\PullImportSummary;
use App\GamesBundle\Model\Pull\PullOperationKind;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Exception\ORMException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Uid\Uuid;

/**
 * Tracks live progress of all pull operations (backup imports, PowerShell imports,
 * manual syncs, and scheduled syncs) in cache and broadcasts updates via Mercure.
 */
abstract class AbstractPullOperationTracker
{
    /** An import without an update for this long is dead (a live one writes every few seconds) */
    public const int STALE_AFTER_SECONDS = 300;

    public const string STALE_MESSAGE = 'The import stopped responding and was closed. Start it again.';
    public const string UNEXPECTED_MESSAGE = 'Unexpected error during the import.';

    /**
     * The imports closed after STALE_AFTER_SECONDS. A sync is not here: its pages wait in the queue for their turn or
     * for a retry, longer than that and without any update.
     */
    protected const array KINDS_CLOSED_WHEN_STALE = [PullOperationKind::BACKUP_IMPORT, PullOperationKind::S_RANK_HISTORY_IMPORT];

    private const int TTL_SECONDS = 3600;
    private const string KEY_OPERATION_PREFIX = 'pull_op_';
    private const string KEY_PROFILE_LATEST_PREFIX = 'pull_op_profile_';

    private const string FALLBACK_DOMAIN = 'games.local';

    public function __construct(
        private readonly CacheItemPoolInterface $cachePool,
        private readonly HubInterface $mercureHub,
        private readonly ?string $gamesDomain = null,
        private readonly ?LoggerInterface $logger = null,
        /** Game profiles of the provider: their owner and the date of their last import; null stores and finds nothing */
        private readonly ?EntityRepository $profileRepository = null,
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    /**
     * Provider segment (e.g. "hoyoverse") used to namespace Mercure topics: profile IDs come from
     * per-provider tables, so topics on the shared games host must not collide across providers.
     */
    abstract protected function getProviderKey(): string;

    /**
     * The Mercure topic of the pull operations of every game profile of one user, for this provider: one topic per
     * user, so that the site's Mercure cookie keeps the same size whatever the number of profiles (see
     * src/CoreBundle/src/Service/Mercure/README.md). The pages filter the updates by profile (operation.profile_id).
     */
    public function getUserTopic(int $userId): string
    {
        $domain = trim((string) $this->gamesDomain);
        if ($domain === '') {
            $domain = self::FALLBACK_DOMAIN;
        }

        return sprintf('https://%s/%s/users/%d/pulls/progress', $domain, $this->getProviderKey(), $userId);
    }

    /**
     * The user owning a game profile (its account's user), or null when unknown: its updates go to that user's topic.
     * Read once, when an operation starts (owner_id).
     */
    private function getProfileOwnerId(int $profileId): ?int
    {
        try {
            return $this->profileRepository?->find($profileId)?->getAccount()?->getUser()?->getId();
        } catch (\Throwable) {
            // No owner: the operation is tracked all the same, and its pages read it when they poll
            return null;
        }
    }

    /**
     * Stores on the profile that its pulls have just been imported. Called by every operation that ends well, also when
     * it brought nothing new; an import that runs without an operation (console commands) calls it itself.
     *
     * An UPDATE instead of a flush: the entity manager may hold the changes of an import that failed. Never throws:
     * tracking an operation never breaks the work it tracks.
     */
    public function recordImport(int $profileId, bool $automatic = false): void
    {
        try {
            $this->profileRepository?->createQueryBuilder('p')
                ->update()
                ->set('p.lastPullsImportAt', ':importedAt')
                ->set('p.lastPullsImportAutomatic', ':automatic')
                ->where('p.id = :id')
                ->setParameter('importedAt', $this->now(), Types::DATETIME_IMMUTABLE)
                ->setParameter('automatic', $automatic, Types::BOOLEAN)
                ->setParameter('id', $profileId)
                ->getQuery()
                ->execute();
        } catch (\Throwable $e) {
            $this->logger?->warning('The date of the last pulls import could not be stored', [
                'profile_id' => $profileId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param array<string, array<string, mixed>>|null $banners Optional per-banner progress (multi-file imports),
     *                                                          keyed by banner with at least "gacha_type" and "name"
     * @return array<string, mixed>
     */
    public function startBackupImport(
        int $profileId,
        ?int $userId,
        string $importerKey,
        string $importerLabel,
        int $estimatedTotal,
        ?array $banners = null,
    ): array {
        $now = $this->now()->format(\DateTimeInterface::ATOM);
        $operation = [
            'id' => Uuid::v4()->toRfc4122(),
            'profile_id' => $profileId,
            'user_id' => $userId,
            // Whose topic gets the updates: the owner of the profile, also for a scheduled sync (no user started it)
            'owner_id' => $this->getProfileOwnerId($profileId) ?? $userId,
            'kind' => PullOperationKind::BACKUP_IMPORT->value,
            'label' => $importerLabel,
            'importer_key' => $importerKey,
            'status' => 'queued',
            'phase' => 'queued',
            'percent' => 0,
            'total' => $estimatedTotal,
            'processed' => 0,
            'imported' => 0,
            'skipped' => 0,
            'updated' => 0,
            'promoted' => 0,
            'warnings' => [],
            'error' => null,
            'banners' => $banners,
            'started_at' => $now,
            'updated_at' => $now,
            'finished_at' => null,
        ];

        $this->saveAndPublish($operation);

        return $operation;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function updateBackupImportProgress(string $operationId, PullImportProgress $progress): ?array
    {
        $operation = $this->getOperation($operationId);
        if ($operation === null) {
            return null;
        }

        $total = max(0, $progress->total);
        $processed = max(0, $progress->processed);
        $percent = $total > 0 ? min(99, (int) floor(($processed / $total) * 100)) : 0;

        $operation['status'] = 'running';
        $operation['phase'] = $progress->phase;
        $operation['total'] = $total;
        $operation['processed'] = $processed;
        $operation['imported'] = $progress->imported;
        $operation['skipped'] = $progress->skipped;
        $operation['percent'] = $percent;
        $operation['warnings'] = $progress->warnings;
        if ($progress->updated !== null) {
            $operation['updated'] = $progress->updated;
        }
        if ($progress->banners !== null) {
            $operation['banners'] = $progress->banners;
        }
        $operation['updated_at'] = $this->now()->format(\DateTimeInterface::ATOM);

        $this->saveAndPublish($operation);

        return $operation;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function completeBackupImport(string $operationId, PullImportSummary $summary): ?array
    {
        $operation = $this->getOperation($operationId);
        if ($operation === null) {
            return null;
        }

        $now = $this->now()->format(\DateTimeInterface::ATOM);
        $operation['status'] = 'completed';
        $operation['phase'] = 'completed';
        $operation['percent'] = 100;
        $operation['total'] = $summary->total;
        $operation['processed'] = $summary->total;
        $operation['imported'] = $summary->imported;
        $operation['skipped'] = $summary->skipped;
        $operation['updated'] = $summary->updated;
        $operation['warnings'] = $summary->warnings;
        if ($summary->banners !== null) {
            $operation['banners'] = $summary->banners;
        }
        $operation['updated_at'] = $now;
        $operation['finished_at'] = $now;

        $this->saveAndPublish($operation);

        return $operation;
    }

    /**
     * An official S-rank history import, tracked per banner group. Its progress and its end go through
     * updateBackupImportProgress() and completeBackupImport(), like a multi-file backup import.
     *
     * @param array<string, string> $bannerNamesByKey Banner key => banner name
     * @return array<string, mixed>
     */
    public function startSRankHistoryImport(int $profileId, ?int $userId, array $bannerNamesByKey): array
    {
        $now = $this->now()->format(\DateTimeInterface::ATOM);
        $banners = [];
        foreach ($bannerNamesByKey as $bannerKey => $bannerName) {
            $banners[(string) $bannerKey] = [
                'gacha_type' => (string) $bannerKey,
                'name' => $bannerName,
                'status' => 'queued',
                'imported' => 0,
                'updated' => 0,
                'error' => null,
            ];
        }

        $operation = [
            'id' => Uuid::v4()->toRfc4122(),
            'profile_id' => $profileId,
            'user_id' => $userId,
            // Whose topic gets the updates: the owner of the profile, also for a scheduled sync (no user started it)
            'owner_id' => $this->getProfileOwnerId($profileId) ?? $userId,
            'kind' => PullOperationKind::S_RANK_HISTORY_IMPORT->value,
            'label' => PullOperationKind::S_RANK_HISTORY_IMPORT->getLabel(),
            'importer_key' => null,
            'status' => 'queued',
            'phase' => 'queued',
            'percent' => 0,
            'total' => count($banners),
            'processed' => 0,
            'imported' => 0,
            'skipped' => 0,
            'updated' => 0,
            'promoted' => 0,
            'warnings' => [],
            'error' => null,
            'banners' => $banners,
            'started_at' => $now,
            'updated_at' => $now,
            'finished_at' => null,
        ];

        $this->saveAndPublish($operation);

        return $operation;
    }

    /**
     * @param array<string, string> $bannerNamesByType Map of bannerKey/gachaType/category => bannerName
     * @return array<string, mixed>
     */
    public function startSyncOperation(
        int $profileId,
        ?int $userId,
        PullOperationKind $kind,
        array $bannerNamesByType,
    ): array {
        $now = $this->now()->format(\DateTimeInterface::ATOM);
        $banners = [];
        foreach ($bannerNamesByType as $bannerKey => $bannerName) {
            $key = (string) $bannerKey;
            $banners[$key] = [
                'gacha_type' => $key,
                'name' => $bannerName,
                'status' => 'queued',
                'pages' => 0,
                'imported' => 0,
                'promoted' => 0,
                'error' => null,
            ];
        }

        $operation = [
            'id' => Uuid::v4()->toRfc4122(),
            'profile_id' => $profileId,
            'user_id' => $userId,
            // Whose topic gets the updates: the owner of the profile, also for a scheduled sync (no user started it)
            'owner_id' => $this->getProfileOwnerId($profileId) ?? $userId,
            'kind' => $kind->value,
            'label' => $kind->getLabel(),
            'importer_key' => null,
            'status' => 'queued',
            'phase' => 'queued',
            'percent' => 0,
            'total' => count($banners),
            'processed' => 0,
            'imported' => 0,
            'skipped' => 0,
            'promoted' => 0,
            'warnings' => [],
            'error' => null,
            'banners' => $banners,
            'started_at' => $now,
            'updated_at' => $now,
            'finished_at' => null,
        ];

        $this->saveAndPublish($operation);

        return $operation;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function recordSyncBannerPage(
        string $operationId,
        string $bannerKey,
        int $newCount,
        int $promotedCount,
        bool $bannerFinished,
        ?string $bannerName = null,
    ): ?array {
        $operation = $this->getOperation($operationId);
        if ($operation === null) {
            return null;
        }

        $banners = is_array($operation['banners'] ?? null) ? $operation['banners'] : [];
        if (!isset($banners[$bannerKey])) {
            $banners[$bannerKey] = [
                'gacha_type' => $bannerKey,
                'name' => $bannerName ?? ('Banner ' . $bannerKey),
                'status' => 'running',
                'pages' => 0,
                'imported' => 0,
                'promoted' => 0,
                'error' => null,
            ];
        }

        $banners[$bannerKey]['pages'] = (int) ($banners[$bannerKey]['pages'] ?? 0) + 1;
        $banners[$bannerKey]['imported'] = (int) ($banners[$bannerKey]['imported'] ?? 0) + $newCount;
        $banners[$bannerKey]['promoted'] = (int) ($banners[$bannerKey]['promoted'] ?? 0) + $promotedCount;
        $banners[$bannerKey]['status'] = $bannerFinished ? 'completed' : 'running';
        // A page was read successfully: a failure recorded by an earlier attempt is stale
        $banners[$bannerKey]['error'] = null;

        $operation['banners'] = $banners;
        $operation = $this->recomputeSyncAggregates($operation);
        $this->saveAndPublish($operation);

        return $operation;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function failSyncBanner(string $operationId, string $bannerKey, string $error, ?string $bannerName = null): ?array
    {
        $operation = $this->getOperation($operationId);
        if ($operation === null) {
            return null;
        }

        $banners = is_array($operation['banners'] ?? null) ? $operation['banners'] : [];
        if (!isset($banners[$bannerKey])) {
            $banners[$bannerKey] = [
                'gacha_type' => $bannerKey,
                'name' => $bannerName ?? ('Banner ' . $bannerKey),
                'status' => 'failed',
                'pages' => 0,
                'imported' => 0,
                'promoted' => 0,
                'error' => $error,
            ];
        } else {
            $banners[$bannerKey]['status'] = 'failed';
            $banners[$bannerKey]['error'] = $error;
        }

        $operation['banners'] = $banners;
        $operation = $this->recomputeSyncAggregates($operation);
        $this->saveAndPublish($operation);

        return $operation;
    }

    /**
     * Text of a failure for the user: the message of an error written for them, a generic text for any other, because a
     * database or PHP error may quote queries and paths. The caller logs the error.
     */
    public static function describeFailure(\Throwable $e): string
    {
        return static::isForTheUser($e) ? $e->getMessage() : self::UNEXPECTED_MESSAGE;
    }

    /**
     * Whether the message of the error was written for the user. A provider adds the exceptions of its API.
     *
     * The importers refuse a file with an \InvalidArgumentException, by contract. Doctrine also throws subclasses of it,
     * whose text describes entities.
     */
    protected static function isForTheUser(\Throwable $e): bool
    {
        return $e instanceof PullImportFailedException
            || $e instanceof UserFacingHttpExceptionInterface
            || ($e instanceof \InvalidArgumentException && !$e instanceof ORMException && !str_starts_with($e::class, 'Doctrine\\'));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function failOperation(string $operationId, string $error): ?array
    {
        $operation = $this->getOperation($operationId);
        if ($operation === null) {
            return null;
        }

        $now = $this->now()->format(\DateTimeInterface::ATOM);
        $operation['status'] = 'failed';
        $operation['phase'] = 'failed';
        $operation['error'] = $error;
        // Banners still waiting or running will never finish
        if (is_array($operation['banners'] ?? null)) {
            foreach ($operation['banners'] as $key => $banner) {
                if (in_array($banner['status'] ?? 'queued', ['queued', 'running'], true)) {
                    $operation['banners'][$key]['status'] = 'failed';
                    $operation['banners'][$key]['error'] ??= $error;
                }
            }
        }
        $operation['updated_at'] = $now;
        $operation['finished_at'] = $now;

        $this->saveAndPublish($operation);

        return $operation;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getOperation(string $operationId): ?array
    {
        $item = $this->cachePool->getItem(self::KEY_OPERATION_PREFIX . $operationId);
        if (!$item->isHit()) {
            return null;
        }

        $value = $item->get();

        return is_array($value) ? $value : null;
    }

    /**
     * Whether the operation has ended. One that is no longer in the cache is not closed: its import can still run.
     */
    public function isClosed(string $operationId): bool
    {
        $operation = $this->getOperation($operationId);

        return $operation !== null && !self::isUnfinished($operation);
    }

    /**
     * Returns the latest operation for the given profile if it is currently queued or running.
     *
     * A dead import (lost message, crashed worker) is closed as failed here, and null is returned: it would block every
     * new import of the profile until its cache entry expires, an hour later.
     *
     * @return array<string, mixed>|null
     */
    public function getActiveOperationForProfile(int $profileId): ?array
    {
        $pointer = $this->cachePool->getItem(self::KEY_PROFILE_LATEST_PREFIX . $profileId);
        if (!$pointer->isHit()) {
            return null;
        }

        $operationId = $pointer->get();
        if (!is_string($operationId) || $operationId === '') {
            return null;
        }

        $operation = $this->getOperation($operationId);
        if ($operation === null) {
            return null;
        }

        if (!self::isUnfinished($operation)) {
            return null;
        }

        if ($this->isStale($operation)) {
            $this->failOperation($operationId, self::STALE_MESSAGE);

            return null;
        }

        return $operation;
    }

    public function hasActiveBackupImport(int $profileId): bool
    {
        return $this->hasActiveOperation($profileId, PullOperationKind::BACKUP_IMPORT);
    }

    /**
     * Whether the latest operation of the profile is of this kind and still queued or running.
     */
    public function hasActiveOperation(int $profileId, PullOperationKind $kind): bool
    {
        $active = $this->getActiveOperationForProfile($profileId);

        return $active !== null && ($active['kind'] ?? null) === $kind->value;
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock?->now() ?? new \DateTimeImmutable();
    }

    /**
     * @param array<string, mixed> $operation
     */
    private static function isUnfinished(array $operation): bool
    {
        return in_array($operation['status'] ?? null, ['queued', 'running'], true);
    }

    /**
     * @param array<string, mixed> $operation
     */
    private function isStale(array $operation): bool
    {
        $updatedAt = is_string($operation['updated_at'] ?? null) ? strtotime($operation['updated_at']) : false;

        return $updatedAt !== false
            && in_array(PullOperationKind::tryFrom((string) ($operation['kind'] ?? '')), static::KINDS_CLOSED_WHEN_STALE, true)
            && $this->now()->getTimestamp() - $updatedAt > self::STALE_AFTER_SECONDS;
    }

    /**
     * @param array<string, mixed> $operation
     * @return array<string, mixed>
     */
    private function recomputeSyncAggregates(array $operation): array
    {
        $banners = is_array($operation['banners'] ?? null) ? $operation['banners'] : [];
        $totalBanners = count($banners);
        $finishedBanners = 0;
        $failedBanners = 0;
        $runningBanners = 0;
        $totalImported = 0;
        $totalPromoted = 0;
        $errors = [];

        foreach ($banners as $banner) {
            $status = (string) ($banner['status'] ?? 'queued');
            $totalImported += (int) ($banner['imported'] ?? 0);
            $totalPromoted += (int) ($banner['promoted'] ?? 0);

            if ($status === 'completed') {
                $finishedBanners++;
            } elseif ($status === 'failed') {
                $finishedBanners++;
                $failedBanners++;
                if (!empty($banner['error'])) {
                    $errors[] = sprintf('%s: %s', (string) ($banner['name'] ?? $banner['gacha_type']), (string) $banner['error']);
                }
            } elseif ($status === 'running') {
                $runningBanners++;
            }
        }

        $now = $this->now()->format(\DateTimeInterface::ATOM);
        $operation['total'] = $totalBanners;
        $operation['processed'] = $finishedBanners;
        $operation['imported'] = $totalImported;
        $operation['promoted'] = $totalPromoted;
        $operation['updated_at'] = $now;
        // An error left by an earlier failed state is stale once a retry succeeds: only the "failed" branch sets it
        $operation['error'] = null;

        if ($totalBanners > 0 && $finishedBanners >= $totalBanners) {
            $operation['percent'] = 100;
            $operation['finished_at'] = $now;
            if ($failedBanners === $totalBanners) {
                $operation['status'] = 'failed';
                $operation['phase'] = 'failed';
                $operation['error'] = implode(' | ', $errors) ?: 'All banner sync streams failed.';
            } else {
                $operation['status'] = 'completed';
                $operation['phase'] = 'completed';
                $operation['warnings'] = $errors;
            }
        } else {
            $operation['status'] = 'running';
            $operation['phase'] = 'syncing';
            // The operation may be resuming after a failure (Messenger retry): drop the closed-state leftovers
            $operation['finished_at'] = null;
            $effectiveProgress = $finishedBanners + ($runningBanners > 0 ? 0.5 : 0.0);
            $operation['percent'] = $totalBanners > 0
                ? min(95, (int) floor(($effectiveProgress / $totalBanners) * 100))
                : 0;
        }

        return $operation;
    }

    /**
     * @param array<string, mixed> $operation
     */
    private function saveAndPublish(array $operation): void
    {
        $operationId = (string) $operation['id'];
        $profileId = (int) $operation['profile_id'];

        // Before publishing: the page reads the profile again as soon as it is told that the operation is over.
        // The official S-rank history does not count: it brings the S only, the other pulls are still to be imported
        if ($operation['status'] === 'completed' && $operation['kind'] !== PullOperationKind::S_RANK_HISTORY_IMPORT->value) {
            $this->recordImport($profileId, $operation['kind'] === PullOperationKind::SCHEDULED_SYNC->value);
        }

        $opItem = $this->cachePool->getItem(self::KEY_OPERATION_PREFIX . $operationId);
        $opItem->set($operation);
        $opItem->expiresAfter(self::TTL_SECONDS);
        $this->cachePool->save($opItem);

        $profileItem = $this->cachePool->getItem(self::KEY_PROFILE_LATEST_PREFIX . $profileId);
        $profileItem->set($operationId);
        $profileItem->expiresAfter(self::TTL_SECONDS);
        $this->cachePool->save($profileItem);

        // An operation started before owner_id existed (cached up to an hour) falls back to who started it
        $ownerId = $operation['owner_id'] ?? $operation['user_id'] ?? null;
        if ($ownerId === null) {
            // Nobody to tell: the pages read the operation when they poll
            return;
        }
        try {
            $topic = $this->getUserTopic((int) $ownerId);
            $this->mercureHub->publish(new Update(
                $topic,
                json_encode([
                    'action' => 'pulls:operation_progress',
                    'operation' => $operation,
                ], JSON_THROW_ON_ERROR),
                true,
            ));
        } catch (\Throwable $e) {
            $this->logger?->warning('PullOperationTracker failed to publish Mercure update', [
                'operation_id' => $operationId,
                'profile_id' => $profileId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
