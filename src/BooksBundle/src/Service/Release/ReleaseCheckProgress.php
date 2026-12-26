<?php

namespace App\BooksBundle\Service\Release;

use App\BooksBundle\Model\Channel;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Uid\Uuid;

/**
 * The last check for new volumes of each library, for the banner of the shelves index: kept in the cache for the pages
 * opened meanwhile, and published on the topic of the library at every step.
 *
 * @phpstan-type Check array{id: string, library: int, status: 'queued'|'running'|'completed'|'failed', total: int, processed: int, unlinked: list<array{id: int, name: string}>, errors: list<array{id: int, name: string}>, error: ?string}
 */
class ReleaseCheckProgress
{
    public const string ACTION = 'releases:progress';

    private const int TTL = 3600;
    /** A check that stops without a word (a worker killed) is forgotten: every shelf saves it again within seconds */
    private const int RUNNING_TTL = 300;

    public function __construct(
        #[Target('books.release_check.cache')]
        private readonly CacheItemPoolInterface $cache,
        private readonly HubInterface           $hub,
        private readonly ?LoggerInterface       $logger = null,
    ) {
    }

    /**
     * @return Check|null
     */
    public function get(int $library): ?array
    {
        return $this->cache->getItem((string) $library)->get();
    }

    /**
     * @param Check|null $check
     */
    public static function isActive(?array $check): bool
    {
        return in_array($check['status'] ?? null, ['queued', 'running'], true);
    }

    /**
     * @return Check
     */
    public function queue(int $library): array
    {
        return $this->save([
            'id' => Uuid::v4()->toRfc4122(),
            'library' => $library,
            'status' => 'queued',
            'total' => 0,
            'processed' => 0,
            'unlinked' => [],
            'errors' => [],
            'error' => null,
        ]);
    }

    /**
     * The check that was waiting, or a new one for a check nobody queued (at night).
     *
     * @return Check
     */
    public function start(int $library, int $total): array
    {
        $check = $this->get($library);
        if (($check['status'] ?? null) !== 'queued') {
            $check = $this->queue($library);
        }

        return $this->save(['status' => 'running', 'total' => $total] + $check);
    }

    /**
     * @param Check $check
     * @return Check
     */
    public function save(array $check): array
    {
        $item = $this->cache->getItem((string) $check['library']);
        $this->cache->save($item->set($check)->expiresAfter($check['status'] === 'running' ? self::RUNNING_TTL : self::TTL));

        try {
            $this->hub->publish(new Update(
                [sprintf(Channel::LIBRARY_ALL, $check['library']), Channel::EVERY_LIBRARY],
                json_encode(['action' => self::ACTION, 'check' => $check], JSON_THROW_ON_ERROR),
                true,
            ));
        } catch (\Throwable $e) {
            // The page also reads it from the index now and then
            $this->logger?->warning('The progress of the check for new volumes could not be published: {error}', ['error' => $e->getMessage()]);
        }

        return $check;
    }
}
