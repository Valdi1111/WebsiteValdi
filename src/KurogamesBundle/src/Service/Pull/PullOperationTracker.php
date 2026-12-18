<?php

namespace App\KurogamesBundle\Service\Pull;

use App\CoreBundle\Service\Mercure\QuickHub;
use App\GamesBundle\Service\AbstractPullOperationTracker;
use App\KurogamesBundle\Repository\KurogamesGameProfileRepository;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Mercure\HubInterface;

/**
 * Pull operations of the Kuro Games profiles. On top of the shared tracker:
 *
 * - it keeps the convene history URL of a URL import next to its operation, in the same pool and for the same
 *   hour, under a key of its own: the operation itself is published on Mercure and returned by the API, and the
 *   queued messages may end in the failure transport, so neither may carry the URL (its record id is a
 *   credential);
 * - it tells a dead operation from a live one. An import whose chain broke (lost message, crashed worker) would
 *   stay "running" until its cache entry expires, an hour later, and block every new import of the profile.
 */
class PullOperationTracker extends AbstractPullOperationTracker
{
    /** An operation that is not updated for this long is dead (a live one writes every few seconds) */
    public const int STALE_AFTER_SECONDS = 300;

    public const string STALE_MESSAGE = 'The import stopped responding and was closed. Start it again.';

    /** Same lifetime as the operations of the shared tracker */
    private const int URL_TTL_SECONDS = 3600;
    private const string KEY_URL_PREFIX = 'pull_op_url_';

    public function __construct(
        #[Target('kurogames.pull_import_status.cache')]
        private readonly CacheItemPoolInterface $cachePool,
        // Short timeouts: a hub that hangs must not hold the import (see the CoreBundle Mercure README)
        #[Autowire(service: QuickHub::class)]
        HubInterface $mercureHub,
        #[Autowire(param: 'games.domain_name')]
        ?string $gamesDomain = null,
        #[Target('kurogames')]
        ?LoggerInterface $logger = null,
        private readonly ?ClockInterface $clock = null,
        private readonly ?KurogamesGameProfileRepository $profileRepository = null,
    ) {
        parent::__construct($cachePool, $mercureHub, $gamesDomain, $logger);
    }

    /**
     * Keeps the raw convene history URL of an operation for its handlers. Never part of the operation data.
     */
    public function storeConveneUrl(string $operationId, #[\SensitiveParameter] string $conveneUrl): void
    {
        $item = $this->cachePool->getItem(self::KEY_URL_PREFIX.$operationId);
        $item->set($conveneUrl);
        $item->expiresAfter(self::URL_TTL_SECONDS);
        $this->cachePool->save($item);
    }

    public function getConveneUrl(string $operationId): ?string
    {
        $item = $this->cachePool->getItem(self::KEY_URL_PREFIX.$operationId);
        $value = $item->isHit() ? $item->get() : null;

        return \is_string($value) && '' !== $value ? $value : null;
    }

    public function forgetConveneUrl(string $operationId): void
    {
        $this->cachePool->deleteItem(self::KEY_URL_PREFIX.$operationId);
    }

    /**
     * Whether the operation still waits for work (queued or running).
     */
    public function isOpen(string $operationId): bool
    {
        return \in_array($this->getOperation($operationId)['status'] ?? null, ['queued', 'running'], true);
    }

    /**
     * The queued or running operation of a profile, unless it is dead: an operation without any update for
     * STALE_AFTER_SECONDS is closed as failed (with its URL) and null is returned, so a new import can start.
     *
     * @return array<string, mixed>|null
     */
    public function getLiveOperationForProfile(int $profileId): ?array
    {
        $operation = $this->getActiveOperationForProfile($profileId);
        if (null === $operation) {
            return null;
        }

        $updatedAt = \is_string($operation['updated_at'] ?? null) ? \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $operation['updated_at']) : false;
        if (false === $updatedAt) {
            return $operation;
        }

        $now = $this->clock?->now() ?? new \DateTimeImmutable();
        if ($now->getTimestamp() - $updatedAt->getTimestamp() <= self::STALE_AFTER_SECONDS) {
            return $operation;
        }

        $operationId = (string) $operation['id'];
        $this->failOperation($operationId, self::STALE_MESSAGE);
        $this->forgetConveneUrl($operationId);

        return null;
    }

    protected function getProfileOwnerId(int $profileId): ?int
    {
        try {
            return $this->profileRepository?->find($profileId)?->getAccount()?->getUser()?->getId();
        } catch (\Throwable) {
            // No owner: the operation is tracked all the same, and its pages read it when they poll
            return null;
        }
    }

    protected function getProviderKey(): string
    {
        return 'kurogames';
    }
}
