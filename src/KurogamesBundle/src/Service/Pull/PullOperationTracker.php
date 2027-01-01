<?php

namespace App\KurogamesBundle\Service\Pull;

use App\GamesBundle\Model\Pull\PullOperationKind;
use App\GamesBundle\Service\AbstractPullOperationTracker;
use App\KurogamesBundle\Repository\KurogamesGameProfileRepository;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Mercure\HubInterface;

/**
 * Pull operations of the Kuro Games profiles. On top of the shared tracker, it keeps the convene history URL of a URL
 * import next to its operation, in the same pool and for the same hour, under a key of its own: the operation itself is
 * published on Mercure and returned by the API, and the queued messages may end in the failure transport, so neither may
 * carry the URL (its record id is a credential).
 */
class PullOperationTracker extends AbstractPullOperationTracker
{
    /** The URL import too: its chain of messages writes every few seconds, unlike the syncs of the other providers */
    protected const array KINDS_CLOSED_WHEN_STALE = [...parent::KINDS_CLOSED_WHEN_STALE, PullOperationKind::POWERSHELL_IMPORT];

    /** Same lifetime as the operations of the shared tracker */
    private const int URL_TTL_SECONDS = 3600;
    private const string KEY_URL_PREFIX = 'pull_op_url_';

    public function __construct(
        #[Target('kurogames.pull_import_status.cache')]
        private readonly CacheItemPoolInterface $cachePool,
        HubInterface $mercureHub,
        #[Autowire(param: 'games.domain_name')]
        ?string $gamesDomain = null,
        #[Target('kurogames')]
        ?LoggerInterface $logger = null,
        ?KurogamesGameProfileRepository $profileRepository = null,
        ?ClockInterface $clock = null,
    ) {
        parent::__construct($cachePool, $mercureHub, $gamesDomain, $logger, $profileRepository, $clock);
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
     * The URL of a failed operation is not read again.
     */
    public function failOperation(string $operationId, string $error): ?array
    {
        $this->forgetConveneUrl($operationId);

        return parent::failOperation($operationId, $error);
    }

    protected function getProviderKey(): string
    {
        return 'kurogames';
    }
}
