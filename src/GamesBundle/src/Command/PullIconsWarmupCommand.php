<?php

namespace App\GamesBundle\Command;

use App\GamesBundle\Service\PullImageWarmup;
use App\GamesBundle\Service\PullItemIconResolverManager;
use Liip\ImagineBundle\Service\FilterService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Generates the images of the items of the games by hand, until the end: PullImageWarmup does it on the worker after each
 * update of a catalog.
 */
#[AsCommand(name: 'games:pulls:warmup-icons', description: 'Generate the cached icons and artworks of the items of the games')]
class PullIconsWarmupCommand extends Command
{
    public function __construct(
        private readonly PullImageWarmup $warmup,
        private readonly PullItemIconResolverManager $resolverManager,
        private readonly FilterService $filterService,
    ) {
        parent::__construct();
    }

    /**
     * @param list<string> $filter
     */
    public function __invoke(
        SymfonyStyle $io,
        #[Option('Only this filter: games_pull_item_icon (the lists) or games_pull_item_preview (the artworks); both when omitted', suggestedValues: PullImageWarmup::FILTERS)]
        array $filter = [],
        #[Option('Only the game with this gameBiz, e.g. hk4e_global, endfield, nte, wuwa')]
        ?string $game = null,
        #[Option('Generate the images again, also the ones already cached')]
        bool $force = false,
    ): int {
        $filters = $filter === [] ? PullImageWarmup::FILTERS : array_values(array_unique($filter));
        $unknown = array_diff($filters, PullImageWarmup::FILTERS);
        if ($unknown !== []) {
            $io->error(sprintf('Unknown filter "%s": use %s.', implode('", "', $unknown), implode(' or ', PullImageWarmup::FILTERS)));

            return Command::INVALID;
        }
        if ($game !== null && !$this->resolverManager->supportsGameBiz($game)) {
            $io->error(sprintf('The pulls of the game "%s" have no images.', $game));

            return Command::INVALID;
        }

        $items = $this->warmup->findItems($game);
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
}
