<?php

namespace App\Tests\GamesBundle\Service\Code;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\CoreBundle\Service\Notification\UnifiedNotificationService;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\GamesBundle\Service\Code\ManualCodeNotifier;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

/**
 * The profiles that miss the same codes share one message; each profile is told about each code once.
 */
class ManualCodeNotifierTest extends TestCase
{
    /** @var list<array{list<string>, UniversalEmbed}> Discord ids of the users, embed */
    private array $sent = [];

    private bool $sendingFails = false;

    private ArrayAdapter $cache;

    private ManualCodeNotifier $notifier;

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();

        $service = $this->createStub(UnifiedNotificationService::class);
        $record = function (array $recipients, UniversalEmbed $embed): void {
            if ($this->sendingFails) {
                throw new \RuntimeException('Queue not available.');
            }
            $this->sent[] = [array_map(static fn (array $recipient): string => (string) $recipient[0]->getDiscordUserId(), $recipients), $embed];
        };
        $service->method('sendToUsers')->willReturnCallback($record);
        $service->method('sendToUser')->willReturnCallback(static fn (User $user, UniversalEmbed $embed, array $platforms) => $record([[$user, $platforms]], $embed));

        $this->notifier = new ManualCodeNotifier($service, new GameProfileEmbedFactory(new MockClock()));
    }

    /**
     * @param list<string> $platforms
     */
    private static function profile(int $id, array $platforms = ['discord']): HoyoverseGameProfile
    {
        $profile = new HoyoverseGameProfile()
            ->setAccount(new HoyoverseAccount()->setUser(new User()->setDiscordUserId('u' . $id)))
            ->setGameName('Honkai Impact 3rd')
            ->setGameUid('10000000' . $id)
            ->setNickname('Captain' . $id)
            ->setIconUrl('https://example.com/hi3.png')
            ->setNotificationPlatforms($platforms);
        new \ReflectionProperty(HoyoverseGameProfile::class, 'id')->setValue($profile, $id);

        return $profile;
    }

    /**
     * @return list<RedeemCode>
     */
    private static function codes(string ...$codes): array
    {
        return array_map(static fn (string $code): RedeemCode => new RedeemCode($code, ['Crystal x30']), $codes);
    }

    /**
     * @param list<HoyoverseGameProfile> $profiles
     * @param list<RedeemCode>           $codes
     */
    private function notify(array $profiles, array $codes): int
    {
        return $this->notifier->notifyProfiles($this->cache, $profiles, $codes, 'Redeem it in game.');
    }

    /**
     * @return list<string> values of the "Code" fields
     */
    private static function codeFields(UniversalEmbed $embed): array
    {
        $fields = array_filter($embed->getFields(), static fn ($field): bool => $field->getName() === 'Code');

        return array_values(array_map(static fn ($field): string => (string) $field->getValue(), $fields));
    }

    public function testEveryNewCodeAndEveryUserInOneMessage(): void
    {
        $profiles = [self::profile(1), self::profile(2), self::profile(3), self::profile(4)];

        $this->assertSame(1, $this->notify($profiles, self::codes('A', 'B', 'C')));

        $this->assertCount(1, $this->sent);
        [$users, $embed] = $this->sent[0];
        $this->assertSame(['u1', 'u2', 'u3', 'u4'], $users);
        $this->assertSame(["`A`\nCrystal x30", "`B`\nCrystal x30", "`C`\nCrystal x30"], self::codeFields($embed));
        $this->assertSame('Honkai Impact 3rd - Code Redeem', $embed->getTitle());
        $this->assertSame("Codes Found - Manual Redemption Required\nRedeem it in game.", $embed->getDescription());

        // Every user reads it: nothing about a player
        $this->assertCount(3, $embed->getFields());
        $this->assertStringNotContainsString('Captain', serialize($embed));
        $this->assertStringNotContainsString('10000000', serialize($embed));

        // The next run has nothing to say
        $this->assertSame(0, $this->notify($profiles, self::codes('A', 'B', 'C')));
        $this->assertCount(1, $this->sent);
    }

    public function testAProfileAddedLaterGetsTheActiveCodesAndTheOthersOnlyTheNewOne(): void
    {
        $this->notify([self::profile(1), self::profile(2)], self::codes('A', 'B'));
        $this->sent = [];

        $this->notify([self::profile(1), self::profile(2), self::profile(3)], self::codes('A', 'B', 'NEW'));

        $this->assertCount(2, $this->sent);
        $this->assertSame(['u1', 'u2'], $this->sent[0][0]);
        $this->assertSame(["`NEW`\nCrystal x30"], self::codeFields($this->sent[0][1]));
        $this->assertStringStartsWith('Code Found', (string) $this->sent[0][1]->getDescription());
        $this->assertSame(['u3'], $this->sent[1][0]);
        $this->assertCount(3, self::codeFields($this->sent[1][1]));
    }

    public function testAProfileThatNobodyCanReachKeepsItsCodesForLater(): void
    {
        $profile = self::profile(1, []);
        $this->assertSame(0, $this->notify([$profile], self::codes('A')));
        // Platform chosen, account not linked
        $this->assertSame(0, $this->notify([$profile->setNotificationPlatforms(['telegram'])], self::codes('A')));
        $this->assertSame([], $this->cache->getValues());

        $this->notify([$profile->setNotificationPlatforms(['discord'])], self::codes('A'));

        $this->assertSame([['u1']], array_column($this->sent, 0));
    }

    public function testAFailedSendRemembersNothing(): void
    {
        $this->sendingFails = true;
        try {
            $this->notify([self::profile(1)], self::codes('A'));
            $this->fail('The error must reach the handler.');
        } catch (\RuntimeException) {
        }
        $this->assertSame([], $this->cache->getValues());

        $this->sendingFails = false;
        $this->notify([self::profile(1)], self::codes('A'));
        $this->assertCount(1, $this->sent);
    }

    public function testTwentyCodesPerMessage(): void
    {
        $this->assertSame(2, $this->notify([self::profile(1), self::profile(2)], self::codes(...array_map(static fn (int $i): string => 'CODE' . $i, range(1, 23)))));

        $this->assertCount(20, self::codeFields($this->sent[0][1]));
        $this->assertCount(3, self::codeFields($this->sent[1][1]));
    }

    public function testACodeWithoutRewardsStillHasAText(): void
    {
        $this->notify([self::profile(1)], [new RedeemCode('A')]);

        $this->assertSame(["`A`\nRewards unknown"], self::codeFields($this->sent[0][1]));
    }

    public function testAnAccountThatCannotRedeemGetsItsPlayerAndTheLinks(): void
    {
        $profile = self::profile(1);

        for ($run = 1; $run <= 2; ++$run) {
            $this->notifier->notifyProfile($this->cache, $profile, self::codes('A', 'B'), 'Not configured.', 'https://example.com/gift');
        }

        $this->assertCount(1, $this->sent);
        $embed = $this->sent[0][1];
        $this->assertSame(["[A](https://example.com/gift?code=A)\nCrystal x30", "[B](https://example.com/gift?code=B)\nCrystal x30"], self::codeFields($embed));
        $this->assertStringContainsString('Captain1', (string) $embed->getFields()[0]->getValue());
    }
}
