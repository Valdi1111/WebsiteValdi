<?php

namespace App\Tests\ElementagamesBundle\Normalizer;

use App\CoreBundle\Entity\User;
use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Service\SilverPalaceService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Accounts and profiles through the serializer of the container, as the API sends them: the session secrets never
 * leave the site and a settings update only changes "active" and the pulls import reminder with its platforms.
 */
class ElementagamesSerializationTest extends KernelTestCase
{
    private static function createAccount(): ElementagamesAccount
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 1);
        $account = (new ElementagamesAccount())
            ->setUser($user)
            ->setAccountUid('880000000001')
            ->setSdkUid('sdk-uid-1')
            ->setEmail('user@example.com')
            ->setChannelToken('secret-channel-token')
            ->setHeiToken('secret-hei-token')
            ->setUdid('secret-udid')
            ->setTokenExpiresAt(new \DateTimeImmutable('2027-01-17 10:00:00'))
            ->setTokenRefreshFailed(true)
            ->setLastTokenRefreshedAt(new \DateTimeImmutable('2026-12-18 10:00:00'));
        (new \ReflectionProperty(ElementagamesAccount::class, 'id'))->setValue($account, 7);

        $profile = self::createProfile();
        $account->addGameProfile($profile);

        return $account;
    }

    private static function createProfile(): ElementagamesGameProfile
    {
        $profile = (new ElementagamesGameProfile())
            ->setGameId(SilverPalaceService::GAME_ID)
            ->setGameBiz(SilverPalaceService::GAME_BIZ)
            ->setGameName('Silver Palace')
            ->setGameUid('978000123456')
            ->setNickname('Silverette')
            ->setLevel(34)
            ->setServerId('978')
            ->setRegion('EU')
            ->setParsedTimezone('Etc/GMT-1')
            ->setNotificationPlatforms(['discord']);
        (new \ReflectionProperty(ElementagamesGameProfile::class, 'id'))->setValue($profile, 70);

        return $profile;
    }

    public function testTheAccountJsonHasTheSessionStateButNoSecret(): void
    {
        $json = json_encode(static::getContainer()->get(NormalizerInterface::class)->normalize(self::createAccount(), 'json'), JSON_THROW_ON_ERROR);
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(7, $data['id']);
        self::assertSame('880000000001', $data['account_uid']);
        self::assertSame('user@example.com', $data['email']);
        self::assertTrue($data['token_refresh_failed']);
        self::assertNotNull($data['token_expires_at']);
        self::assertNotNull($data['last_token_refreshed_at']);
        foreach (['channel_token', 'hei_token', 'udid', 'user'] as $hidden) {
            self::assertArrayNotHasKey($hidden, $data);
        }
        self::assertStringNotContainsString('secret-', $json);
        self::assertCount(1, $data['game_profiles']);
    }

    public function testTheProfileJsonHasAnImportOnlyPullTrackerAndItsReminder(): void
    {
        $data = static::getContainer()->get(NormalizerInterface::class)->normalize(self::createAccount()->getGameProfiles()->first(), 'json');

        self::assertIsArray($data);
        self::assertSame('978000123456', $data['game_uid']);
        self::assertSame('Silverette', $data['nickname']);
        self::assertSame('Etc/GMT-1', $data['timezone']);
        self::assertTrue($data['supports_code_redeem']);
        self::assertTrue($data['supports_pulls']);
        self::assertFalse($data['supports_manual_pulls']);
        self::assertFalse($data['supports_pull_sync']);
        self::assertNull($data['last_pulls_import_at']);
        self::assertTrue($data['pulls_reminder']);
        self::assertSame(30, $data['pulls_reminder_days']);
        self::assertSame(['discord'], $data['notification_platforms']);
        self::assertArrayNotHasKey('pulls_reminder_sent_at', $data);
        self::assertArrayNotHasKey('account', $data);
    }

    public function testASettingsUpdateOnlyChangesActiveAndTheReminder(): void
    {
        $profile = self::createProfile();

        static::getContainer()->get(DenormalizerInterface::class)->denormalize([
            'active' => false,
            'nickname' => 'Hacked',
            'game_uid' => '1',
            'level' => 99,
            'pulls_reminder' => false,
            'pulls_reminder_days' => 45,
            'notification_platforms' => ['telegram'],
            'last_pulls_import_at' => '2026-12-01T10:00:00+01:00',
        ], ElementagamesGameProfile::class, 'json', [AbstractNormalizer::OBJECT_TO_POPULATE => $profile]);

        self::assertFalse($profile->isActive());
        self::assertSame('Silverette', $profile->getNickname());
        self::assertSame('978000123456', $profile->getGameUid());
        self::assertSame(34, $profile->getLevel());
        self::assertFalse($profile->isPullsReminder());
        self::assertSame(45, $profile->getPullsReminderDays());
        self::assertSame(['telegram'], $profile->getNotificationPlatforms());
        self::assertNull($profile->getLastPullsImportAt());
    }
}
