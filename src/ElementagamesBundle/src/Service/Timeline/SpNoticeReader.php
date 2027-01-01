<?php

namespace App\ElementagamesBundle\Service\Timeline;

use App\GamesBundle\Entity\TimelineDate;
use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Model\Timeline\TimelineKind;
use App\GamesBundle\Service\Timeline\NoticePeriodParser;
use App\GamesBundle\Service\Timeline\NoticeText;
use App\GamesBundle\Service\Timeline\TimelineReaderInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Events and banners of Silver Palace from its in-game notices. A notice appears when its event starts, so the next ones
 * are not there. Each server has a file, with the same times ("server time"): this is the European one.
 *
 * The notices have an end of their own too, but it was a day early for an event.
 */
class SpNoticeReader implements TimelineReaderInterface
{
    private const string PATH = '/1.0/Release';
    private const string LANGUAGE = 'en_US';

    /** Tab of the events, and notices with an end */
    private const int TYPE_EVENT = 2;
    private const int END_TYPE_DATED = 2;

    /** Names of the two limited banners in the game */
    private const array BANNERS = [
        'Limited-Time Repertoire' => TimelineItem::CATEGORY_CHARACTER,
        'Limited-Time Monologue' => TimelineItem::CATEGORY_WEAPON,
    ];

    public function __construct(
        #[Target('elementagames.notices.client')]
        private readonly HttpClientInterface $client,
        private readonly NoticePeriodParser $parser,
    ) {
    }

    public function getProvider(): string
    {
        return 'elementagames';
    }

    public function getGame(): string
    {
        return 'sp';
    }

    public function getKinds(): array
    {
        return [TimelineKind::Event, TimelineKind::Banner];
    }

    public function read(): array
    {
        try {
            $answer = $this->client->request('GET', self::PATH, ['query' => ['userPlatform' => 'windows_oversea_release', 'language' => self::LANGUAGE]])->toArray();
        } catch (HttpClientExceptionInterface $e) {
            throw new \RuntimeException(sprintf('The in-game notices could not be read: %s', $e->getMessage()), 0, $e);
        }

        $items = [];
        foreach (is_array($answer['ret']['data'] ?? null) ? $answer['ret']['data'] : [] as $notice) {
            $content = array_find(is_array($notice['contentList'] ?? null) ? $notice['contentList'] : [], static fn (mixed $content): bool => ($content['languageType'] ?? null) === self::LANGUAGE);
            if (($notice['noticeType'] ?? null) !== self::TYPE_EVENT || ($notice['endTimeType'] ?? null) !== self::END_TYPE_DATED || ($notice['isDelete'] ?? 0) !== 0
                || !is_int($notice['noticeId'] ?? null) || !is_string($content['shortTitle'] ?? null) || !is_string($content['noticeContent'] ?? null)) {
                continue;
            }

            $title = NoticeText::line($content['shortTitle']);
            $lines = NoticeText::lines($content['noticeContent']);
            $text = NoticeText::after($lines, 'Event Duration');
            // The bundles of the shop have a duration too
            if ($text === null || preg_match('/\b(?:Packs?|Bundles?)\b/', $title)) {
                continue;
            }

            // "From server launch until ...": the notice appears when its event starts
            $shownAt = is_int($notice['pushTime'] ?? null) ? TimelineDate::fromTimestamp(intdiv($notice['pushTime'], 1000)) : null;
            $period = $this->parser->parse($text, $title, fallbackStart: $shownAt);
            if ($period === null) {
                continue;
            }

            $name = preg_match('/"([^"]+)"/', $title, $match) ? $match[1] : $title;
            $category = array_find(self::BANNERS, static fn (string $category, string $banner): bool => str_starts_with($title, $banner));
            $featured = $category !== null ? self::findFeatured($lines) : [];
            $items[] = new TimelineItem(
                kind: $category !== null ? TimelineKind::Banner : TimelineKind::Event,
                key: (string) $notice['noticeId'],
                name: implode(', ', $featured) ?: $name,
                start: $period->start,
                end: $period->end,
                category: $category,
                label: $category !== null ? $name : null,
                description: NoticeText::before($lines, 'Event Duration') ?? self::describeRewards($lines),
                // The catalog is searched by name
                featured: array_map(static fn (string $item): array => ['item_id' => null, 'name' => $item], $featured),
            );
        }

        return $items;
    }

    /**
     * @param list<string> $lines
     */
    private static function describeRewards(array $lines): ?string
    {
        $rewards = NoticeText::after($lines, 'Event Rewards');

        return $rewards !== null ? 'Rewards: ' . ltrim($rewards, '◆ ') : null;
    }

    /**
     * Limited 5-star character "Cinderella" and 4-star characters "Bentham", "Argos", and "Firtho"
     *
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private static function findFeatured(array $lines): array
    {
        $text = strstr((NoticeText::after($lines, 'Rate-Up \w+') ?? '') . ' 4-star', '4-star', true);

        preg_match_all('/"([^"]+)"/', $text, $matches);

        return $matches[1];
    }
}
