<?php

namespace App\GamesBundle\Command;

use App\GamesBundle\Model\Game\PullItemIconQuery;
use App\GamesBundle\Service\PullItemIconResolverManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsCommand(
    name: 'games:pulls:icon-resolvers',
    description: 'Show the image URLs that each source gives for an item of a game',
)]
class PullIconResolversCommand extends Command
{
    public function __construct(
        private readonly PullItemIconResolverManager $resolverManager,
        #[Target('games.pull_icon_fetch.client')]
        private readonly HttpClientInterface $httpClient,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('game', 'g', InputOption::VALUE_REQUIRED, 'gameBiz, e.g. hk4e_global, hkrpg_global, nap_global, endfield')
            ->addOption('id', null, InputOption::VALUE_OPTIONAL, 'Id of the item')
            ->addOption('name', null, InputOption::VALUE_OPTIONAL, 'English name of the item')
            ->addOption('type', 't', InputOption::VALUE_OPTIONAL, 'Type of the item (Character, Weapon, Light Cone, Agents, W-Engine, Bangboo, char, weapon)')
            ->addOption('check-http', null, InputOption::VALUE_NONE, 'Request the URLs and show the status and the size');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $gameBiz = (string) $input->getOption('game');

        if ($gameBiz === '' || !$this->resolverManager->supportsGameBiz($gameBiz)) {
            $io->error(sprintf('The pulls of the game "%s" have no images.', $gameBiz));
            return Command::FAILURE;
        }

        $query = new PullItemIconQuery(
            itemId: $input->getOption('id') ?: null,
            name: $input->getOption('name') ?: null,
            itemType: $input->getOption('type') ?: null,
        );

        $checkHttp = (bool) $input->getOption('check-http');
        $candidates = $this->resolverManager->resolveCandidateUrlsDetailedByGameBiz($gameBiz, $query);

        if ($candidates === []) {
            $io->warning('No source for this game.');
            return Command::SUCCESS;
        }

        $iconRows = [];
        $previewRows = [];
        foreach ($candidates as $entry) {
            $iconRows[] = [
                $entry['priority'],
                $entry['resolver'],
                $entry['url'] ?? ($entry['error'] ? 'ERR: ' . $entry['error'] : '(null)'),
                $checkHttp ? $this->checkHttp($entry['url']) : '-',
            ];

            if ($entry['supports_preview']) {
                $previewRows[] = [
                    $entry['priority'],
                    $entry['resolver'],
                    $entry['preview_url'] ?? ($entry['preview_error'] ? 'ERR: ' . $entry['preview_error'] : '(null: icon)'),
                    $checkHttp ? $this->checkHttp($entry['preview_url']) : '-',
                ];
            }
        }

        $io->section('Icon');
        $io->table(['Priority', 'Resolver', 'Resolved URL', 'HTTP Check'], $iconRows);

        // Artwork of the click-to-zoom preview (filter games_pull_item_preview); without one the preview uses the icon
        $io->section('Artwork (preview)');
        if ($previewRows === []) {
            $io->text('No source has an artwork: the preview shows the icon.');
        } else {
            $io->table(['Priority', 'Resolver', 'Resolved URL', 'HTTP Check'], $previewRows);
        }

        return Command::SUCCESS;
    }

    private function checkHttp(?string $url): string
    {
        if ($url === null) {
            return '-';
        }

        try {
            $resp = $this->httpClient->request('GET', $url);
            $status = $resp->getStatusCode();
            $body = $status === 200 ? $resp->getContent(false) : '';
            $ct = $resp->getHeaders(false)['content-type'][0] ?? '?';

            return sprintf('HTTP %d (%s, %d B)', $status, explode(';', $ct)[0], strlen($body));
        } catch (\Throwable $e) {
            return 'ERR: ' . $e->getMessage();
        }
    }
}
