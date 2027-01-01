<?php

namespace App\KurogamesBundle\Service\Timeline;

use App\GamesBundle\Model\Timeline\GameVersions;
use App\GamesBundle\Service\Timeline\NoticePeriodParser;
use App\GamesBundle\Service\Timeline\NoticeText;
use App\KurogamesBundle\Service\Sdk\KurogamesSdkClient;
use App\KurogamesBundle\Service\WutheringWavesService;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The notices that Wuthering Waves shows to its players: one public file, the same on every server.
 */
class WwNoticeClient
{
    private const string PATH = '/gamenotice/' . KurogamesSdkClient::PROJECT_ID . '/' . WutheringWavesService::SERVER_IDS[WutheringWavesService::REGION_EUROPE] . '/en.json';

    private const array TABS = ['game', 'recommend'];

    private const int CATEGORY_BANNER = 3;

    public function __construct(
        #[Target('kurogames.notices.client')]
        private readonly HttpClientInterface $client,
        private readonly NoticePeriodParser $parser,
    ) {
    }

    /**
     * @return array{notices: list<array{title: string, is_banner: bool, image_url: ?string, lines: list<string>}>, patch_notes: list<string>, versions: GameVersions}
     *
     * @throws \RuntimeException when the notices cannot be read
     */
    public function fetch(): array
    {
        try {
            $tabs = $this->client->request('GET', self::PATH)->toArray();
        } catch (HttpClientExceptionInterface $e) {
            throw new \RuntimeException(sprintf('The in-game notices could not be read: %s', $e->getMessage()), 0, $e);
        }

        $notices = [];
        $patchNotes = [];
        $versions = [];
        foreach (self::TABS as $tab) {
            foreach (is_array($tabs[$tab] ?? null) ? $tabs[$tab] : [] as $row) {
                if (!is_string($row['tabTitle'] ?? null) || !is_string($row['content'] ?? null)) {
                    continue;
                }
                $title = NoticeText::line($row['tabTitle']);
                $lines = NoticeText::lines($row['content']);
                if (str_contains($title, 'Patch Notes') && preg_match('/\bVersion (\d+\.\d+)/', $title, $match)) {
                    $patchNotes = $lines;
                    // The version is out at the end of its maintenance
                    $maintenance = $this->parser->parse(NoticeText::after($lines, 'Maintenance Time(?=:)') ?? '', $title);
                    $versions[$match[1]] = ['start' => $maintenance?->end, 'end' => null];
                    continue;
                }
                $notices[] = [
                    'title' => $title,
                    'is_banner' => ($row['category'] ?? null) === self::CATEGORY_BANNER,
                    'image_url' => is_string($row['tabBanner'] ?? null) && str_starts_with($row['tabBanner'], 'https://') ? $row['tabBanner'] : null,
                    'lines' => $lines,
                ];
            }
        }

        return ['notices' => $notices, 'patch_notes' => $patchNotes, 'versions' => new GameVersions($versions)];
    }
}
