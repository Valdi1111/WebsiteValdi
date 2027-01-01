<?php

namespace App\Tests\GamesBundle\Service\Code;

use App\GamesBundle\Entity\GameCode;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Service\Code\GameCodes;
use App\Tests\GamesBundle\Fixtures\InMemoryGameCodeRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The codes of a game follow the list of the source, and what the site knows about a code survives its changes.
 */
class GameCodesTest extends TestCase
{
    private InMemoryGameCodeRepository $repository;

    private MockClock $clock;

    private GameCodes $gameCodes;

    protected function setUp(): void
    {
        $this->repository = new InMemoryGameCodeRepository();
        $this->clock = new MockClock('2027-01-01 12:00:00', 'UTC');
        $this->gameCodes = new GameCodes($this->repository, $this->clock);
    }

    /**
     * @return list<GameCode>
     */
    private function update(string ...$codes): array
    {
        return $this->gameCodes->update('hi3', array_map(static fn (string $code): RedeemCode => new RedeemCode($code, ['Crystal x30']), $codes));
    }

    private function find(string $code): GameCode
    {
        return array_find($this->repository->codes, static fn (GameCode $saved): bool => $saved->getCode() === $code) ?? self::fail($code . ' is not saved.');
    }

    /**
     * @return list<string>
     */
    private function active(string $game = 'hi3'): array
    {
        return array_map(static fn (GameCode $code): string => $code->getCode(), $this->repository->findActive($game));
    }

    public function testANewCodeIsSaved(): void
    {
        $codes = $this->update('B', 'A');

        // In the order of the source
        $this->assertSame(['B', 'A'], array_map(static fn (GameCode $code): string => $code->getCode(), $codes));
        $this->assertSame($codes, $this->repository->codes);
        $this->assertTrue($codes[0]->isActive());
        $this->assertFalse($codes[0]->isAnnounced());
        $this->assertSame(['Crystal x30'], $codes[0]->getRewards());
        $this->assertSame('2027-01-01 12:00:00', $codes[0]->getSeenAt()->format('Y-m-d H:i:s'));
    }

    public function testAKnownCodeKeepsItsRowAndTheDateWhenItWasFirstSeen(): void
    {
        [$code] = $this->update('A');
        $this->clock->sleep(86400);

        $codes = $this->update('A', 'NEW');

        $this->assertSame([$code, $this->find('NEW')], $codes);
        $this->assertCount(2, $this->repository->codes);
        $this->assertSame('2027-01-01', $code->getSeenAt()->format('Y-m-d'));
        $this->assertSame('2027-01-02', $this->find('NEW')->getSeenAt()->format('Y-m-d'));
    }

    public function testACodeThatLeavesTheListIsNotActiveAndNotDeleted(): void
    {
        $this->update('A', 'B');

        $this->assertSame([$this->find('B')], $this->update('B'));

        $this->assertSame(['B'], $this->active());
        $this->assertFalse($this->find('A')->isActive());
    }

    public function testACodeThatComesBackIsActiveAgainAndStaysAnnounced(): void
    {
        $this->gameCodes->markAnnounced($this->update('A', 'B'));
        $this->update('B');
        $this->clock->sleep(86400);

        $codes = $this->update('A', 'B');

        $this->assertSame(['A', 'B'], $this->active());
        $this->assertCount(2, $this->repository->codes);
        $this->assertTrue($codes[0]->isAnnounced());
        $this->assertSame('2027-01-01', $codes[0]->getSeenAt()->format('Y-m-d'));
    }

    public function testACodeFollowsTheCaseOfTheSource(): void
    {
        $this->gameCodes->update('fg', [new RedeemCode('winter')]);
        $codes = $this->gameCodes->update('fg', [new RedeemCode('Winter')]);

        $this->assertCount(1, $this->repository->codes);
        $this->assertSame('Winter', $codes[0]->getCode());
    }

    public function testTheLastCodeLeavesTheListToo(): void
    {
        $this->update('A');

        $this->assertSame([], $this->update());
        $this->assertSame([], $this->active());

        $this->update('A');
        $this->assertSame(['A'], $this->active());
        $this->assertCount(1, $this->repository->codes);
    }

    public function testTheRewardsFollowTheSourceAndStayWhenItLosesThem(): void
    {
        [$code] = $this->gameCodes->update('hi3', [new RedeemCode('A')]);
        $this->assertSame([], $code->getRewards());

        $this->update('A');
        $this->assertSame(['Crystal x30'], $code->getRewards());

        $this->gameCodes->update('hi3', [new RedeemCode('A', ['Crystal x60'])]);
        $this->assertSame(['Crystal x60'], $code->getRewards());

        $this->gameCodes->update('hi3', [new RedeemCode('A')]);
        $this->assertSame(['Crystal x60'], $code->getRewards());

        $this->update('B');
        $this->assertSame(['Crystal x60'], $code->getRewards(), 'A code that left the list keeps its rewards, for the history');
    }

    public function testEachGameHasItsOwnCodes(): void
    {
        $this->update('A', 'B');

        $this->gameCodes->update('nte', [new RedeemCode('A')]);

        $this->assertSame(['A', 'B'], $this->active());
        $this->assertSame(['A'], $this->active('nte'));
        $this->assertCount(3, $this->repository->codes);
    }

    /**
     * PHP turns such a key of an array into a number.
     */
    public function testACodeMadeOfDigits(): void
    {
        $this->gameCodes->markAnnounced($this->update('12345678'));

        $codes = $this->update('12345678');

        $this->assertCount(1, $this->repository->codes);
        $this->assertSame('12345678', $codes[0]->getCode());
        $this->assertTrue($codes[0]->isAnnounced());
    }

    public function testMarkAnnounced(): void
    {
        $codes = $this->update('A', 'B');

        $this->gameCodes->markAnnounced([$codes[1]]);

        $this->assertSame(['B'], $this->repository->announced());
    }
}
