<?php

namespace App\Tests\HoyoverseBundle\Service;

use App\CoreBundle\Model\Notification\EmbedField;
use App\GamesBundle\Model\GameNotes\GameNotesDailies;
use App\GamesBundle\Presenter\DailiesPresenter;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\GamesBundle\Status\Section\DailiesSection;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Model\ParsedCookie;
use App\HoyoverseBundle\Model\RuntimeAccountData;
use App\HoyoverseBundle\Service\GenshinImpactService;
use App\HoyoverseBundle\Service\HoyolabUtilsService;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Genshin Impact dailies from a real-shaped dailyNote payload, through the application serializer: the commissions and
 * the daily reward of the Adventurers' Guild.
 */
class GenshinImpactDailiesTest extends KernelTestCase
{
    /**
     * @param array<string, mixed> $data dailyNote "data"
     */
    private function dailies(array $data): GameNotesDailies
    {
        self::bootKernel();

        $service = new GenshinImpactService(new NullLogger());
        $service->setDenormalizer(static::getContainer()->get('serializer'));
        $service->setHoyolabUtils(new HoyolabUtilsService());
        $service->setNotesCache(new ArrayAdapter());
        $service->setNotesClock(new MockClock());
        $service->setHoyolabClient(new MockHttpClient(new MockResponse(
            json_encode(['retcode' => 0, 'message' => 'OK', 'data' => $data], JSON_THROW_ON_ERROR),
            ['response_headers' => ['content-type' => 'application/json']]
        )));

        return $service->getDailiesData(new RuntimeAccountData()
            ->setParsedCookie(new ParsedCookie()->setLtokenV2('v2_test')->setLtuidV2('100000001')->setLtmidV2('mid_test'))
            ->setGameProfile(self::profile()));
    }

    private static function profile(): HoyoverseGameProfile
    {
        return new HoyoverseGameProfile()->setGameId(GenshinImpactService::GAME_ID)->setGameName('Genshin Impact')->setGameUid('700000001')->setRegion('os_euro');
    }

    /**
     * @return iterable<string, array{int, ?bool, bool, string, list<array{string, string}>}>
     */
    public static function provideDailies(): iterable
    {
        yield 'all claimed' => [4, true, true, 'Done', [['Daily Tasks', '4/4'], ["Adventurers' Guild Reward", 'Claimed']]];
        yield 'reward not claimed' => [4, false, false, "Adventurers' Guild Reward Not claimed yet", [['Daily Tasks', '4/4'], ["Adventurers' Guild Reward", 'Not claimed yet']]];
        yield 'commissions left' => [2, false, false, "Daily Tasks 2/4, Adventurers' Guild Reward Not claimed yet", [['Daily Tasks', '2/4'], ["Adventurers' Guild Reward", 'Not claimed yet']]];
        yield 'reward not sent, commissions done' => [4, null, true, 'Done', [['Daily Tasks', '4/4']]];
        yield 'reward not sent, commissions left' => [3, null, false, 'Daily Tasks 3/4', [['Daily Tasks', '3/4']]];
    }

    /**
     * @param list<array{string, string}> $expectedFields
     */
    #[DataProvider('provideDailies')]
    public function testTheDailiesAreCompleteOnlyWhenTheGuildRewardIsClaimed(int $finished, ?bool $rewardReceived, bool $allDone, string $summary, array $expectedFields): void
    {
        $data = ['finished_task_num' => $finished, 'total_task_num' => 4];
        if ($rewardReceived !== null) {
            $data['is_extra_task_reward_received'] = $rewardReceived;
        }

        $dailies = $this->dailies($data);

        self::assertSame($allDone, $dailies->allDone());

        $presenter = new DailiesPresenter(new GameProfileEmbedFactory(new MockClock()));
        self::assertSame($summary, new DailiesSection($presenter)->summarize(self::profile(), $dailies)->value);
        self::assertSame($expectedFields, array_map(
            static fn (EmbedField $field): array => [$field->getName(), $field->getValue()],
            array_slice($presenter->present(self::profile(), $dailies, 'Dailies')->getFields(), GameProfileEmbedFactory::HEADER_FIELD_COUNT)
        ));
    }
}
