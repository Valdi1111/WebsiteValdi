<?php

namespace App\GamesBundle\Service;

use App\GamesBundle\Message\WarmUpPullImagesMessage;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Service\Profile\GameProfileRegistry;
use App\GamesBundle\Service\Pull\Card\PullCardBuilderRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Service\FilterService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Makes the images of the items of a game that are not there yet: the icon of the lists and the artwork opened with a
 * click. Every update of a catalog starts it, and the pages show no image before it (PullItemIconUrlBuilder).
 *
 * The operations_async worker has other tasks: a run stops after a minute, and queues the next one.
 */
class PullImageWarmup
{
    public const array FILTERS = [PullItemIconUrlBuilder::FILTER_NAME, PullItemIconUrlBuilder::PREVIEW_FILTER_NAME];

    private const int MAX_SECONDS = 60;

    public function __construct(
        private readonly GameProfileRegistry $profiles,
        private readonly PullCardBuilderRegistry $pullBuilders,
        private readonly PullItemIconResolverManager $resolverManager,
        private readonly PullItemIconUrlBuilder $urlBuilder,
        private readonly FilterService $filterService,
        private readonly EntityManagerInterface $entityManager,
        private readonly MessageBusInterface $bus,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function start(string $gameBiz): void
    {
        $this->bus->dispatch(new WarmUpPullImagesMessage($gameBiz));
    }

    #[AsMessageHandler]
    public function run(WarmUpPullImagesMessage $message): void
    {
        $end = $this->clock->now()->modify(sprintf('+%d seconds', self::MAX_SECONDS));
        $made = $failed = 0;
        foreach (array_keys($this->findItems($message->gameBiz)) as $path) {
            if ($message->after !== null && strcmp($path, $message->after) <= 0) {
                continue;
            }
            foreach (self::FILTERS as $filter) {
                try {
                    $made += (int) $this->filterService->warmUpCache($path, $filter);
                } catch (\Exception $e) {
                    // The next update of the catalog tries again. Some items of the catalogs have no image at all
                    ++$failed;
                    $this->logger->debug('Pull item image not made', ['path' => $path, 'filter' => $filter, 'error' => $e->getMessage()]);
                }
            }
            if ($this->clock->now() >= $end) {
                $this->bus->dispatch(new WarmUpPullImagesMessage($message->gameBiz, $path));
                break;
            }
        }
        if ($made > 0) {
            $this->logger->info(sprintf('Pull item images of %s: %d made, %d could not be made.', $message->gameBiz, $made, $failed));
        }
    }

    /**
     * The items of the catalogs, and the ones of the stored pulls: a catalog can have thousands of items that are no
     * prizes, and a pull added by hand can have a name of its own.
     *
     * @param ?string $gameBiz null for every game
     *
     * @return array<string, string> path of the images in the filter sets => name of the item, in the order of the paths
     */
    public function findItems(?string $gameBiz = null): array
    {
        $items = [];
        foreach ($gameBiz === null ? $this->resolverManager->getGameBizs() : [$gameBiz] as $biz) {
            foreach ($this->resolverManager->getCatalogItems($biz) as $item) {
                $path = $this->urlBuilder->buildPathByGameBiz($biz, $item);
                if ($path !== null) {
                    $items[$path] = (string) ($item->name ?? $item->itemId);
                }
            }
        }

        foreach ($this->profiles->getProviders() as $provider) {
            /** @var GameProfileInterface $profile */
            foreach ($this->entityManager->getRepository($provider->getProfileClass())->findAll() as $profile) {
                $biz = (string) $profile->getGameBiz();
                if (($gameBiz !== null && $biz !== $gameBiz) || !$this->resolverManager->supportsGameBiz($biz)) {
                    continue;
                }
                foreach ($this->pullBuilders->find($profile)?->buildExport($profile)->banners ?? [] as $rows) {
                    foreach ($rows as $row) {
                        $path = $this->urlBuilder->buildRowPathByGameBiz($biz, $row);
                        if ($path !== null) {
                            $items[$path] = (string) $row['name'];
                        }
                    }
                }
            }
        }
        ksort($items, SORT_STRING);

        return $items;
    }
}
