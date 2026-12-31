<?php

namespace App\Tests\GamesBundle\Chat\Command;

use App\CoreBundle\Attribute\AsChatCommand;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Chat\ChatChoice;
use App\CoreBundle\Model\Chat\ChatPlatform;
use App\CoreBundle\Model\Chat\ChatReply;
use App\CoreBundle\Model\Chat\ChatRequest;
use App\CoreBundle\Model\Chat\ChatUser;
use App\CoreBundle\Model\Notification\EmbedField;
use App\CoreBundle\Service\UserRoleResolver;
use App\GamesBundle\Chat\ChatProfileSelector;
use App\GamesBundle\Chat\Command\RedeemChatCommand;
use App\GamesBundle\Model\Code\CodeRedeemerInterface;
use App\GamesBundle\Model\Code\CodeRedeemResult;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\GamesBundle\Service\Profile\GameProfileRegistry;
use App\GamesBundle\Service\Status\GameProfileStatusCollector;
use App\Tests\CoreBundle\Chat\Fixtures\RecordingLogger;
use App\Tests\GamesBundle\Chat\Fixtures\GamesChatWorld;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * /redeem over the profiles of GamesChatWorld, with the real selector and registry: the codes of "full_game" and
 * "checkin_game" can be redeemed, those of "plain_game" cannot.
 */
class RedeemChatCommandTest extends TestCase
{
    private GamesChatWorld $world;
    private RedeemChatCommand $command;
    private RecordingLogger $logger;
    private User $user;

    /** @var list<array{int, string}> profile id and code of each redemption */
    private array $redeemed = [];
    /** @var array<int, CodeRedeemResult|\Throwable> by profile id, a success when missing */
    private array $results = [];

    protected function setUp(): void
    {
        $this->world = new GamesChatWorld();
        $this->logger = new RecordingLogger();
        $this->user = GamesChatWorld::user(42);

        $roleResolver = $this->createStub(UserRoleResolver::class);
        $roleResolver->method('getReachableRoleNames')->willReturnCallback(static fn (User $user): array => $user->getRoles());
        $registry = new GameProfileRegistry([$this->world->fake], $roleResolver, ['fake' => GamesChatWorld::ROLE_FAKE]);

        $redeemer = $this->createStub(CodeRedeemerInterface::class);
        $redeemer->method('supports')->willReturnCallback(static fn (GameProfileInterface $profile): bool => in_array($profile->getGameBiz(), ['full_game', 'checkin_game'], true));
        $redeemer->method('redeem')->willReturnCallback(function (GameProfileInterface $profile, string $code): CodeRedeemResult {
            $this->redeemed[] = [(int) $profile->getId(), $code];
            $result = $this->results[(int) $profile->getId()] ?? CodeRedeemResult::redeemed('Code redeemed.');

            return $result instanceof \Throwable ? throw $result : $result;
        });
        // A redeemer of another provider comes first: the one that supports the profile is used
        $otherRedeemer = $this->createStub(CodeRedeemerInterface::class);
        $otherRedeemer->method('supports')->willReturn(false);
        $otherRedeemer->method('redeem')->willThrowException(new \LogicException('Not its profile.'));

        $this->command = new RedeemChatCommand(
            // No section asked by /redeem: the collector is never read
            new ChatProfileSelector($registry, $this->createStub(GameProfileStatusCollector::class), 'games.example.test'),
            [$otherRedeemer, $redeemer],
            new GameProfileEmbedFactory(new MockClock()),
            $this->logger,
        );
    }

    /**
     * @param array<string, string> $arguments
     */
    private function execute(array $arguments): ChatReply
    {
        return $this->command->execute(new ChatRequest(ChatPlatform::Discord, new ChatUser($this->user, ChatPlatform::Discord, 'd42'), 'redeem', null, $arguments));
    }

    /**
     * @param array<string, string> $arguments
     *
     * @return array<string, string|int> value by name
     */
    private function suggest(string $option, array $arguments = []): array
    {
        $choices = $this->command->autocomplete(new ChatUser($this->user, ChatPlatform::Discord, 'd42'), null, $option, '', $arguments);

        return array_column(array_map(static fn (ChatChoice $choice): array => ['name' => $choice->name, 'value' => $choice->value], $choices), 'value', 'name');
    }

    public function testOnlyTheUserSeesTheAnswer(): void
    {
        $attribute = new \ReflectionClass(RedeemChatCommand::class)->getAttributes(AsChatCommand::class)[0]->newInstance();

        $this->assertTrue($attribute->ephemeral);
    }

    public function testTheCodeIsRedeemedOnEveryProfileOfTheGameWithTheResultOfEach(): void
    {
        $this->world->profile($this->user, 1, nickname: 'Nelly', uid: '700000001');
        $this->world->profile($this->user, 2, nickname: 'Milo', uid: '700000002');
        // Its codes cannot be redeemed: it does not make the game ambiguous
        $this->world->profile($this->user, 3, 'plain_game');
        $this->results[2] = CodeRedeemResult::refused('This code was already used.');

        $reply = $this->execute(['code' => ' giftcode1 ']);

        $this->assertSame([[1, 'GIFTCODE1'], [2, 'GIFTCODE1']], $this->redeemed);
        $this->assertCount(1, $reply->embeds);
        $this->assertSame('Full Game - Code Redeem', $reply->embeds[0]->getTitle());
        $this->assertSame('`GIFTCODE1`', $reply->embeds[0]->getDescription());
        $this->assertSame(
            [['✅', 'Nelly (700000001)', 'Code redeemed.'], ['⚠️', 'Milo (700000002)', 'This code was already used.']],
            array_map(static fn (EmbedField $field): array => [$field->getIcon(), $field->getName(), $field->getValue()], $reply->embeds[0]->getFields()),
        );
    }

    public function testAnUnexpectedErrorDoesNotHideTheOtherResults(): void
    {
        $this->world->profile($this->user, 1);
        $this->world->profile($this->user, 2);
        $this->results[1] = new \RuntimeException('secret-token', 7);

        $fields = $this->execute(['code' => 'GIFTCODE1'])->embeds[0]->getFields();

        $this->assertSame([ChatReply::ERROR, 'Code redeemed.'], array_map(static fn (EmbedField $field): string => $field->getValue(), $fields));
        $this->assertCount(1, $this->logger->records);
        $this->assertStringNotContainsString('secret-token', $this->logger->dump());
    }

    public function testProfilesOfSeveralGamesAreRefusedUntilOneIsChosen(): void
    {
        $this->world->profile($this->user, 1, nickname: 'Nelly');
        $this->world->profile($this->user, 2, 'checkin_game');

        $this->assertSame(
            '⚠️ A code belongs to one game: choose it with the game option (Full Game, Checkin Game).',
            $this->execute(['code' => 'GIFTCODE1'])->text,
        );
        $this->assertSame([], $this->redeemed);

        $this->execute(['code' => 'GIFTCODE1', 'game' => 'ci']);
        $this->execute(['code' => 'GIFTCODE1', 'profile' => 'nelly']);
        $this->assertSame([[2, 'GIFTCODE1'], [1, 'GIFTCODE1']], $this->redeemed);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedCodes(): iterable
    {
        yield 'too short' => ['ABC'];
        yield 'too long' => [str_repeat('A', 33)];
        yield 'two words' => ['GIFT CODE'];
        yield 'link' => ['https://example.test/gift?code=GIFTCODE1'];
        yield 'new line' => ["GIFT\nCODE"];
    }

    #[DataProvider('malformedCodes')]
    public function testAMalformedCodeIsRefusedWithoutTryingIt(string $code): void
    {
        $this->world->profile($this->user, 1);

        $this->assertSame('⚠️ A code has 4 to 32 letters and digits.', $this->execute(['code' => $code])->text);
        $this->assertSame([], $this->redeemed);
    }

    public function testAGameWhoseCodesCannotBeRedeemedIsRefused(): void
    {
        $this->world->profile($this->user, 3, 'plain_game');

        $this->assertSame('⚠️ None of your profiles is of a game whose codes can be redeemed from here.', $this->execute(['code' => 'GIFTCODE1'])->text);
        foreach ([['game' => 'plain'], ['profile' => 'fake:3']] as $options) {
            $this->assertMatchesRegularExpression('/^⚠️ The codes of .+ cannot be redeemed from here\.$/u', (string) $this->execute(['code' => 'GIFTCODE1'] + $options)->text);
        }
        // The refusals of the selector are passed on
        $this->assertSame('⚠️ ' . ChatProfileSelector::NOT_FOUND, $this->execute(['code' => 'GIFTCODE1', 'profile' => 'fake:9'])->text);
        $this->assertSame([], $this->redeemed);
    }

    public function testSuggestionsKeepOnlyTheGamesWhoseCodesCanBeRedeemed(): void
    {
        $this->world->profile($this->user, 1, nickname: 'Nelly', uid: '700000001');
        $this->world->profile($this->user, 2, 'checkin_game', nickname: 'Milo', uid: '700000002');
        $this->world->profile($this->user, 3, 'plain_game');

        $this->assertSame(['full', 'ci'], array_values($this->suggest('game')));
        $this->assertSame(['Full Game · Nelly (700000001)' => 'fake:1', 'Checkin Game · Milo (700000002)' => 'fake:2'], $this->suggest('profile'));
        $this->assertSame(['Checkin Game · Milo (700000002)' => 'fake:2'], $this->suggest('profile', ['game' => 'ci']));
        $this->assertSame([], $this->suggest('code'));
    }
}
