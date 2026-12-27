<?php

namespace App\AnimeBundle\Command;

use App\AnimeBundle\Exception\AutomaticDownloadRefusedException;
use App\AnimeBundle\Exception\CacheAnimeNotFoundException;
use App\AnimeBundle\Model\EpisodeDownloadRequest;
use App\AnimeBundle\Service\EpisodeDownloadManager;
use Doctrine\ORM\EntityManagerInterface;
use ElephantIO\Client;
use Exception;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\ErrorHandler\Error\UndefinedMethodError;

/**
 * Not used at the moment: it does not reconnect after a network drop. An external node client listens to the socket
 * instead and sends an HTTP POST to the API when a new episode is released.
 */
#[AsCommand(name: 'anime:aw-socket-listener', description: 'Start anime world socket listener')]
class AnimeAwSocketListener extends Command
{
    private ?Client $client;

    public function __construct(
        #[Target('anime.aw_handler')]
        private readonly LoggerInterface        $logger,
        private readonly EpisodeDownloadManager $downloadManager,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(param: 'anime.animeworld.api_url')]
        private readonly string                 $awApiUrl,
        #[Autowire(param: 'anime.animeworld.client_id')]
        private readonly string                 $awClientId,
        #[Autowire(param: 'anime.animeworld.api_key')]
        private readonly string                 $awApiKey,
        ?string                                 $name = null)
    {
        parent::__construct($name);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->createClient();
        while (true) {
            try {
                $packet = $this->client->drain();
                if (!$packet || !$packet->event) {
                    continue;
                }
                try {
                    $this->{"handle" . str_replace('_', '', ucwords($packet->event, "_"))}($packet->data);
                } catch (UndefinedMethodError $e) {
                    $this->logger->error($e->getMessage());
                }
            } catch (Exception $e) {
                $this->logger->error("Error while parsing data from socket.io", ['exception' => $e]);
                sleep(3);
                $this->destroyClient();
                $this->createClient();
                continue;
            }
        }
        return Command::SUCCESS;
    }

    public function createClient(): void
    {
        $this->client = Client::create($this->awApiUrl, [
            'client' => Client::CLIENT_4X,
            'logger' => $this->logger,
            'transport' => 'websocket',
        ]);
        $this->client->connect();
        $this->client->emit('authorization', [
            'auth' => [
                'clientId' => $this->awClientId,
                'apiKey' => $this->awApiKey,
            ]
        ]);
    }

    public function destroyClient(): void
    {
        $this->client->disconnect();
        $this->client = null;
    }

    protected function handleAuthorized(array $data): void
    {
        $this->logger->info("Successfully connected", [
            'id' => $data['auth']['id'],
            'usersId' => $data['auth']['usersId'],
            'scopes' => $data['auth']['scopes'],
        ]);
    }

    protected function handleUnauthenticated(array $data): void
    {
    }

    protected function handleUnauthorized(array $data): void
    {
    }

    protected function handleAuthorizationExpired(array $data): void
    {
    }

    protected function handleAuthorizationExceeded(array $data): void
    {
    }

    protected function handleAuthorizationFlooded(array $data): void
    {
    }

    protected function handleDisconnect(array $data): void
    {
    }

    /**
     * Event dispatched when a new anime is added.
     * @param array{
     *     metadata: array{id: int, date: int},
     *     anime: array{id: int, title: string, jtitle: string, categories: ?string[], link: string, dub: bool, image: string, cover: ?string, trailer: ?string, malId: ?int, anilistId: ?int}
     * } $data
     * @return void
     * @throws Exception
     */
    protected function handleEventAnime(array $data): void
    {
    }

    /**
     * Event dispatched when a new episode is added.
     * @param array{
     *     metadata: array{id: int, date: int},
     *     anime: array{id: int, title: string, jtitle: string, categories: ?string[], link: string, dub: bool, image: string, cover: ?string, trailer: ?string, malId: ?int, anilistId: ?int},
     *     episode: array{id: int, number: int|float|string, doubleEpisode: bool, link: string}
     * } $data
     * @return void
     * @throws Exception
     */
    protected function handleEventEpisode(array $data): void
    {
        $this->logger->info("Received EventEpisode", [
            'id' => $data['anime']['id'],
            'title' => $data['anime']['title'],
            'episode' => $data['episode']['link'],
        ]);
        if ($data['anime']['dub']) {
            return;
        }
        $downloadReq = new EpisodeDownloadRequest()
            ->setUrl($data['episode']['link'])
            ->setDelay(60);
        try {
            $results = $this->downloadManager->processDownloadRequest($downloadReq);
            if (!count($results)) {
                $this->logger->error("No episode found!", ['episode' => $data['episode']]);
                return;
            }

            $download = $results[0]->getDownload();
            $triggerTracker = $download->getTriggerTracker();
            $this->logger->info("Added episode!", [
                'outcome' => $results[0]->getOutcome()->value,
                'file' => $download->getFile(),
                'episode' => $download->getEpisode(),
                'tracker' => $triggerTracker?->getTracker(),
                'trackerId' => $triggerTracker?->getTrackerId(),
            ]);
        } catch (CacheAnimeNotFoundException|AutomaticDownloadRefusedException $e) {
            $this->logger->warning($e->getMessage());
        } finally {
            // Long-running process: never reuse season folders or downloads cached in the entity manager
            $this->entityManager->clear();
        }
    }

    /**
     * Event dispatched when new news is added.
     * @param array{
     *     metadata: array{id: int, date: int},
     *     news: array{id: int, title: string, link: string, description: string, image: string, categories: ?string[]}
     * } $data
     * @return void
     * @throws Exception
     */
    protected function handleEventNews(array $data): void
    {
    }

}
