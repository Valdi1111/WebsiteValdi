<?php

namespace App\GamesBundle\Command;

use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Service\Profile\GameProfileRegistry;
use App\GamesBundle\Service\Pull\Card\PullCardBuilderRegistry;
use App\GamesBundle\Service\PullItemIconResolverManager;
use App\GamesBundle\Service\PullItemIconUrlBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Service\FilterService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Generates the images of the pulled items before a page asks for them, one at a time. The rows are those of the CSV
 * export, so the paths are the ones of the pulls page.
 */
#[AsCommand(name: 'app:pulls:warmup-icons', description: 'Generate the cached icons and artworks of the items of the stored pulls')]
class PullIconsWarmupCommand extends Command
{
    /** The filters of the item images: the thumbnails of the lists, then the artworks opened with a click */
    public const array FILTERS = [PullItemIconUrlBuilder::FILTER_NAME, PullItemIconUrlBuilder::PREVIEW_FILTER_NAME];

    public function __construct(
        private readonly GameProfileRegistry $profiles,
        private readonly PullCardBuilderRegistry $pullBuilders,
        private readonly PullItemIconResolverManager $resolverManager,
        private readonly PullItemIconUrlBuilder $iconUrlBuilder,
        private readonly FilterService $filterService,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    /**
     * @param list<string> $filter
     */
    public function __invoke(
        SymfonyStyle $io,
        #[Option('Only this filter: games_pull_item_icon (the lists) or games_pull_item_preview (the artworks); both when omitted', suggestedValues: self::FILTERS)]
        array $filter = [],
        #[Option('Only the game with this gameBiz, e.g. hk4e_global, endfield, nte, wuwa')]
        ?string $game = null,
        #[Option('Generate the images again, also the ones already cached')]
        bool $force = false,
    ): int {
        $filters = $filter === [] ? self::FILTERS : array_values(array_unique($filter));
        $unknown = array_diff($filters, self::FILTERS);
        if ($unknown !== []) {
            $io->error(sprintf('Unknown filter "%s": use %s.', implode('", "', $unknown), implode(' or ', self::FILTERS)));

            return Command::INVALID;
        }
        if ($game !== null && !$this->resolverManager->supportsGameBiz($game)) {
            $io->error(sprintf('The pulls of the game "%s" have no images.', $game));

            return Command::INVALID;
        }

        $items = $this->findItems($game);
        $generated = 0;
        $cached = 0;
        $errors = [];
        $progress = $io->createProgressBar(count($items) * count($filters));
        foreach ($items as $path => $name) {
            foreach ($filters as $filterName) {
                try {
                    if ($this->filterService->warmUpCache($path, $filterName, null, $force)) {
                        ++$generated;
                    } else {
                        ++$cached;
                    }
                } catch (\Exception $e) {
                    // An image that cannot be downloaded, resized or written does not stop the others
                    $errors[] = [$name, $path, $filterName, $e->getMessage()];
                }
                $progress->advance();
            }
        }
        $progress->finish();
        $io->newLine(2);

        if ($errors !== []) {
            $io->warning(sprintf('%d image(s) could not be generated:', count($errors)));
            $io->table(['Item', 'Path', 'Filter', 'Error'], $errors);
        }
        $summary = sprintf('%d item(s), filter(s) %s: %d image(s) generated, %d already cached, %d error(s).',
            count($items),
            implode(', ', $filters),
            $generated,
            $cached,
            count($errors),
        );
        $errors === [] ? $io->success($summary) : $io->note($summary);

        return $errors === [] ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @return array<string, string> path of the image in the filter sets => name of the item, without duplicates
     */
    private function findItems(?string $game): array
    {
        $items = [];
        foreach ($this->profiles->getProviders() as $provider) {
            /** @var GameProfileInterface $profile */
            foreach ($this->entityManager->getRepository($provider->getProfileClass())->findAll() as $profile) {
                $gameBiz = (string) $profile->getGameBiz();
                if (($game !== null && $gameBiz !== $game) || !$this->resolverManager->supportsGameBiz($gameBiz)) {
                    continue;
                }

                foreach ($this->pullBuilders->find($profile)?->buildExport($profile)->banners ?? [] as $rows) {
                    foreach ($rows as $row) {
                        $path = $this->iconUrlBuilder->buildRowPathByGameBiz($gameBiz, $row);
                        if ($path !== null) {
                            $items[$path] = (string) $row['name'];
                        }
                    }
                }
            }
        }
        ksort($items);

        return $items;
    }
}
