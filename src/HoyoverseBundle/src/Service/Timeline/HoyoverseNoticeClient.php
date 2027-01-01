<?php

namespace App\HoyoverseBundle\Service\Timeline;

use App\GamesBundle\Service\Timeline\NoticeText;
use App\HoyoverseBundle\Model\Notice\HoyoverseNotice;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The notices that a HoYoverse game shows to its players. They are public, and the same for everybody: the uid is only
 * there because the list is empty without one.
 *
 * They are the ones of the European server. Each server has its own, with the same times ("04:00 server time").
 */
class HoyoverseNoticeClient
{
    /**
     * By slug: the two hosts, the parameters, and the zone of the times marked as local ("t_lc"). Zenless Zone Zero has no
     * list, because its own leaves out most of the notices. Tears of Themis has one server for everybody.
     */
    private const array GAMES = [
        'gi' => [
            'list' => 'https://sg-hk4e-api.hoyoverse.com',
            'content' => 'https://sg-hk4e-api-static.hoyoverse.com',
            'query' => ['game' => 'hk4e', 'game_biz' => 'hk4e_global', 'bundle_id' => 'hk4e_global', 'platform' => 'pc', 'region' => 'os_euro', 'level' => 60],
            'local' => 'server time',
        ],
        'zzz' => [
            'list' => null,
            'content' => 'https://sg-announcement-static.hoyoverse.com',
            'query' => ['game' => 'nap', 'game_biz' => 'nap_global', 'bundle_id' => 'nap_global', 'platform' => 'pc', 'region' => 'prod_gf_eu', 'level' => 60, 'channel_id' => 1],
            'local' => 'server time',
        ],
        'hi3' => [
            'list' => 'https://sg-announcement-common.hoyoverse.com',
            'content' => 'https://sg-announcement-common-static.hoyoverse.com',
            'query' => ['game' => 'bh3', 'game_biz' => 'bh3_global', 'bundle_id' => 'bh3_usa', 'platform' => 'pc', 'region' => 'eur01', 'level' => 88, 'channel_id' => 1],
            'local' => 'server time',
        ],
        'tot' => [
            'list' => 'https://sg-announcement-common.hoyoverse.com',
            'content' => 'https://sg-announcement-common-static.hoyoverse.com',
            'query' => ['game' => 'nxx', 'game_biz' => 'nxx_global', 'bundle_id' => 'com.miHoYo.tot.glb', 'platform' => 'android', 'region' => 'glb_prod_wd01', 'level' => 50, 'channel_id' => 1],
            'local' => 'UTC+9',
        ],
    ];

    private const string UID = '100000000';

    public function __construct(
        #[Target('hoyoverse.notices.client')]
        private readonly HttpClientInterface $client,
    ) {
    }

    /**
     * @param string $game slug
     *
     * @return list<HoyoverseNotice>
     *
     * @throws \RuntimeException when the notices cannot be read
     */
    public function fetch(string $game): array
    {
        ['list' => $listHost, 'content' => $contentHost, 'query' => $query, 'local' => $local] = self::GAMES[$game];
        $path = sprintf('/common/%s/announcement/api/', $query['game_biz']);
        $query['lang'] = 'en';

        $listed = [];
        if ($listHost !== null) {
            foreach ($this->request($listHost . $path . 'getAnnList', $query + ['uid' => self::UID]) as $tab) {
                foreach (is_array($tab['list'] ?? null) ? $tab['list'] : [] as $row) {
                    $listed[$row['ann_id'] ?? 0] = $row + ['type' => $tab['type_id'] ?? null];
                }
            }
        }

        $notices = [];
        foreach ($this->request($contentHost . $path . 'getAnnContent', $query) as $row) {
            $id = $row['ann_id'] ?? null;
            if (!is_int($id) || !is_string($row['content'] ?? null) || ($listHost !== null && !isset($listed[$id]))) {
                continue;
            }
            $meta = $listed[$id] ?? [];
            $image = $row['banner'] ?? null;

            $notices[] = new HoyoverseNotice(
                id: $id,
                title: NoticeText::line((string) ($row['title'] ?? '')),
                subtitle: NoticeText::line((string) ($row['subtitle'] ?? '')),
                imageUrl: is_string($image) && str_starts_with($image, 'https://') ? $image : self::findImage($row['content']),
                lines: NoticeText::lines(self::writeZones($row['content'], $local)),
                type: $meta['type'] ?? null,
                tag: $meta['tag_label'] ?? null,
            );
        }

        return $notices;
    }

    /**
     * @param array<string, int|string> $query
     *
     * @return list<array<string, mixed>>
     */
    private function request(string $url, array $query): array
    {
        try {
            $answer = $this->client->request('GET', $url, ['query' => $query])->toArray();
        } catch (HttpClientExceptionInterface $e) {
            throw new \RuntimeException(sprintf('The in-game notices could not be read: %s', $e->getMessage()), 0, $e);
        }
        if (($answer['retcode'] ?? null) !== 0 || !is_array($answer['data']['list'] ?? null)) {
            throw new \RuntimeException(sprintf('The in-game notices could not be read: %s', is_string($answer['message'] ?? null) ? $answer['message'] : 'unknown answer'));
        }

        // The notices shown as a picture are apart
        $pictures = is_array($answer['data']['pic_list'] ?? null) ? $answer['data']['pic_list'] : [];

        return array_values(array_filter([...$answer['data']['list'], ...$pictures], is_array(...)));
    }

    /**
     * The game shows a time in the zone of its tag, <t class="t_lc"> for the server and <t class="t_gl"> for UTC+8. The
     * other texts write the zone after the time.
     */
    private static function writeZones(string $content, string $local): string
    {
        return preg_replace_callback(
            '~<t\s[^<>]*class="t_(lc|gl)"[^<>]*>(.*?)</t>~is',
            static fn (array $match): string => sprintf('%s (%s)', trim($match[2]), strtolower($match[1]) === 'gl' ? 'UTC+8' : $local),
            html_entity_decode($content, ENT_QUOTES | ENT_HTML5),
        ) ?? $content;
    }

    /**
     * Tears of Themis has the picture only in the text.
     */
    private static function findImage(string $content): ?string
    {
        return preg_match('~<img[^<>]+src="(https://[^"]+)"~i', html_entity_decode($content, ENT_QUOTES | ENT_HTML5), $match) ? $match[1] : null;
    }
}
