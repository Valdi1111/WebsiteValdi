<?php

namespace App\AnimeBundle\Command;

use App\AnimeBundle\Exception\AnimeLibraryBusyException;
use App\AnimeBundle\Exception\CacheAnimeNotFoundException;
use App\AnimeBundle\Exception\InvalidEpisodeNumberException;
use App\AnimeBundle\Exception\ProviderFetchException;
use App\AnimeBundle\Exception\ScrapeParsingException;
use App\AnimeBundle\Exception\SiteUnavailableException;
use App\AnimeBundle\Exception\UnsupportedWebsiteException;
use App\AnimeBundle\Model\EpisodeDownloadOutcome;
use App\AnimeBundle\Model\EpisodeDownloadRequest;
use App\AnimeBundle\Model\EpisodeDownloadResult;
use App\AnimeBundle\Service\EpisodeDownloadManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Same as "Add download" in the site: scrape a provider page and create, retry or refuse a download for each of its
 * episodes (see the bundle README, "Creating downloads").
 */
#[AsCommand(name: 'anime:add-download', description: 'Scrape an AnimeWorld or AnimeUnity page and queue its episodes for download')]
class AnimeAddDownloadCommand extends Command
{
    public function __construct(
        private readonly EpisodeDownloadManager $downloadManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('url', InputArgument::REQUIRED, 'Episode page URL, with the host (e.g. https://www.animeworld.ac/play/<anime>/<episode>)')
            ->addOption('all', 'a', InputOption::VALUE_NONE, 'Every episode of the anime page, not only the episode of the URL (AnimeWorld; AnimeUnity always returns every episode)')
            ->addOption('no-filter', 'f', InputOption::VALUE_NONE, 'Also anime that are not in a cached tracker list: the first tracker of the page becomes the trigger tracker')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would be done, without saving anything nor touching any file')
            ->setHelp(<<<'HELP'
                Scrapes the page with its provider, then for each episode:
                  - <info>Queued</info>: a new download, in the season folder of its trigger tracker (or the temp folder), numbered with its offset;
                  - <info>Queued again</info> / <info>Downloading again</info>: the same episode already had a download (failed, interrupted, or republished with a new page);
                  - <comment>Already queued</comment> / <comment>Already downloaded</comment> / <comment>Downloading right now</comment>: nothing to do;
                  - <comment>Waiting for link</comment>: the page has no download link yet, an automatic retry looks for it every hour;
                  - <error>Refused</error>: the series follows another provider, or the file name belongs to another download.

                <info>php %command.full_name% https://www.animeworld.ac/play/kusuriya-no-hitorigoto-3.abc12/xYz34</info>
                <info>php %command.full_name% --all --dry-run https://www.animeworld.ac/play/kusuriya-no-hitorigoto-3.abc12/xYz34</info>
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $url = (string) $input->getArgument('url');
        $dryRun = (bool) $input->getOption('dry-run');

        $downloadReq = new EpisodeDownloadRequest()
            ->setUrl($url)
            ->setAll((bool) $input->getOption('all'))
            ->setFilter(!$input->getOption('no-filter'))
            ->setSave(!$dryRun);

        try {
            $results = $this->downloadManager->processDownloadRequest($downloadReq);
        } catch (UnsupportedWebsiteException) {
            $io->error(sprintf('No provider handles %s: use an AnimeWorld or AnimeUnity episode URL, with the host.', $url));
            return Command::INVALID;
        } catch (CacheAnimeNotFoundException $e) {
            $io->error([$e->getMessage(), 'Add the anime to your list (and refresh the list cache), or use --no-filter.']);
            return Command::FAILURE;
        } catch (InvalidEpisodeNumberException $e) {
            $io->error([$e->getMessage(), 'Check the episode offset of its season folder.']);
            return Command::FAILURE;
        } catch (SiteUnavailableException|ProviderFetchException|ScrapeParsingException $e) {
            $io->error(['The provider page could not be read.', $e->getMessage()]);
            return Command::FAILURE;
        } catch (AnimeLibraryBusyException $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        if ($results === []) {
            $io->warning('No episode found on the page.');
            return Command::SUCCESS;
        }

        $io->table(['Download', 'Episode', 'Folder', 'File', 'Result'], array_map($this->row(...), $results));
        $io->text($this->summary($results));

        if ($dryRun) {
            $io->note('Dry run: nothing was saved and no file was touched.');
        }

        return Command::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function row(EpisodeDownloadResult $result): array
    {
        $download = $result->getDownload();
        $episode = $download->getEpisode() === $download->getOriginalEpisode()
            ? (string) $download->getEpisode()
            : sprintf('%s → %s', $download->getOriginalEpisode(), $download->getEpisode());

        return [
            $download->getId() !== null ? '#' . $download->getId() : 'new',
            $episode,
            $download->getFolder() ?? '-',
            $download->getFile() ?? '-',
            $result->getOutcome()->label() . ($result->getMessage() ? "\n" . $result->getMessage() : ''),
        ];
    }

    /**
     * "3 episodes: 2 Queued, 1 Already downloaded"
     *
     * @param list<EpisodeDownloadResult> $results
     */
    private function summary(array $results): string
    {
        $counts = [];
        foreach ($results as $result) {
            $label = $result->getOutcome()->label();
            $counts[$label] = ($counts[$label] ?? 0) + 1;
        }

        $parts = [];
        foreach ($counts as $label => $count) {
            $parts[] = "$count $label";
        }
        $queued = count(array_filter($results, static fn(EpisodeDownloadResult $r) => $r->getOutcome()->isQueued()));

        return sprintf('%d episode(s): %s. %s', count($results), implode(', ', $parts), $queued > 0 ? "$queued queued for the workers." : 'Nothing queued.');
    }
}
