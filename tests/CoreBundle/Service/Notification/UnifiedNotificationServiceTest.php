<?php

namespace App\Tests\CoreBundle\Service\Notification;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\CoreBundle\Service\Notification\DiscordEmbedTransformer;
use App\CoreBundle\Service\Notification\TelegramHtmlRenderer;
use App\CoreBundle\Service\Notification\TelegramParsedown;
use App\CoreBundle\Service\Notification\UnifiedNotificationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Notifier\ChatterInterface;
use Symfony\Component\Notifier\Message\ChatMessage;

/**
 * One user or several: one Discord message with every mention, one Telegram message for each chat.
 */
class UnifiedNotificationServiceTest extends TestCase
{
    private const array BOTH = ['discord', 'telegram'];

    /** @var list<ChatMessage> */
    private array $messages = [];

    private UnifiedNotificationService $service;

    protected function setUp(): void
    {
        $chatter = $this->createStub(ChatterInterface::class);
        $chatter->method('send')->willReturnCallback(function (ChatMessage $message): null {
            $this->messages[] = $message;

            return null;
        });
        $this->service = new UnifiedNotificationService($chatter, new DiscordEmbedTransformer(), new TelegramHtmlRenderer(new TelegramParsedown()));
    }

    private static function user(?string $discord, ?string $telegram): User
    {
        $user = new User()->setDiscordUserId($discord);

        return $telegram !== null ? $user->setTelegramChatId($telegram) : $user;
    }

    private static function embed(): UniversalEmbed
    {
        return new UniversalEmbed()->setTitle('Codes')->addField('Code', "`GIFT`\nAstrite x50", icon: '💰');
    }

    /**
     * @return list<string> the mentions of a Discord message, the chat id of a Telegram one
     */
    private function sent(): array
    {
        return array_map(
            static fn (ChatMessage $message): string => $message->getTransport() . ' ' . ($message->getTransport() === 'discord' ? $message->getSubject() : $message->getOptions()->toArray()['chat_id']),
            $this->messages,
        );
    }

    public function testOneUserGetsOneMessageOnEachPlatform(): void
    {
        $this->service->sendToUser(self::user('11', '91'), self::embed(), self::BOTH);

        $this->assertSame(['discord <@11>', 'telegram 91'], $this->sent());
        $this->assertSame('Codes', $this->messages[0]->getOptions()->toArray()['embeds'][0]['title']);
        // As code: a tap copies it
        $this->assertStringContainsString('<code>GIFT</code>', $this->messages[1]->getSubject());
    }

    public function testSeveralUsersShareTheDiscordMessageAndGetTheirOwnTelegramOne(): void
    {
        $this->service->sendToUsers([
            [self::user('11', '91'), self::BOTH],
            [self::user('12', '92'), ['Discord']],
            [self::user('13', '93'), ['telegram']],
            [self::user('14', '94'), []],
        ], self::embed());

        $this->assertSame(['discord <@11> <@12>', 'telegram 91', 'telegram 93'], $this->sent());
    }

    public function testAUserWithTwoProfilesIsMentionedOnce(): void
    {
        $user = self::user('11', '91');

        $this->service->sendToUsers([[$user, self::BOTH], [$user, ['discord']], [self::user('12', null), self::BOTH]], self::embed());

        $this->assertSame(['discord <@11> <@12>', 'telegram 91'], $this->sent());
    }

    public function testNothingIsSentWhenNobodyCanBeReached(): void
    {
        $this->service->sendToUsers([[self::user(null, ''), self::BOTH], [self::user('11', '91'), []]], self::embed());
        $this->service->sendToUsers([], self::embed());

        $this->assertSame([], $this->messages);
    }

    /**
     * @return iterable<string, array{User, list<string>, bool}>
     */
    public static function reachability(): iterable
    {
        yield 'platform on, account linked' => [self::user('11', null), ['discord'], true];
        yield 'one of the two' => [self::user(null, '91'), self::BOTH, true];
        yield 'another letter case' => [self::user('11', null), ['DISCORD'], true];
        yield 'platform on, account not linked' => [self::user('11', null), ['telegram'], false];
        yield 'no platform' => [self::user('11', '91'), [], false];
    }

    /**
     * @param list<string> $platforms
     */
    #[DataProvider('reachability')]
    public function testIsReachable(User $user, array $platforms, bool $expected): void
    {
        $this->assertSame($expected, UnifiedNotificationService::isReachable($user, $platforms));

        // It says what the sending does
        $this->service->sendToUser($user, self::embed(), $platforms);
        $this->assertSame($expected, $this->messages !== []);
    }
}
