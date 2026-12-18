<?php

namespace App\Tests\ElementagamesBundle\Model\Sdk;

use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Model\Sdk\ElementaLoginResult;
use App\ElementagamesBundle\Model\Sdk\ElementaRole;
use App\ElementagamesBundle\Model\Sdk\ElementaSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Answers of the login API read into the SDK models: login sessions (strict for a login, with the current session as
 * fallback for a session read) and passport roles.
 */
class ElementaSdkModelsTest extends TestCase
{
    private static function current(): ElementaSession
    {
        return new ElementaSession('current-channel-token', 'current-hei-token', 'udid-1');
    }

    public function testLoginAnswerWithEveryField(): void
    {
        $result = ElementaLoginResult::fromAnswer([
            'channelToken' => ' channel-token ',
            'heiToken' => 'hei-token',
            'passportId' => 880000000001,
            'sdkUid' => 'sdk-uid',
            'expireTime' => '1798675200999',
        ]);

        self::assertNotNull($result);
        self::assertSame('channel-token', $result->channelToken, 'Trimmed');
        self::assertSame('hei-token', $result->heiToken);
        self::assertSame('880000000001', $result->passportId, 'Numeric ids become strings');
        self::assertSame('sdk-uid', $result->sdkUid);
        self::assertSame(1_798_675_200, $result->expiresAt?->getTimestamp(), 'Milliseconds, rounded down to the second');
        self::assertSame(date_default_timezone_get(), $result->expiresAt?->getTimezone()->getName());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideIncompleteLogins(): iterable
    {
        $complete = ['channelToken' => 'channel-token', 'heiToken' => 'hei-token', 'passportId' => '880000000001'];

        yield 'no channel token' => [['channelToken' => null] + $complete];
        yield 'blank hei token' => [['heiToken' => '   '] + $complete];
        yield 'no passport id' => [array_diff_key($complete, ['passportId' => true])];
        yield 'passport id as an object' => [['passportId' => ['id' => 1]] + $complete];
        yield 'empty answer' => [[]];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('provideIncompleteLogins')]
    public function testALoginAnswerNeedsBothTokensAndThePassportId(array $data): void
    {
        self::assertNull(ElementaLoginResult::fromAnswer($data));
    }

    public function testASessionReadFallsBackToTheCurrentTokensWithoutPassportId(): void
    {
        $result = ElementaLoginResult::fromAnswer(['expireTime' => 1_798_675_200_000], self::current());

        self::assertNotNull($result);
        self::assertSame('current-channel-token', $result->channelToken);
        self::assertSame('current-hei-token', $result->heiToken);
        self::assertSame('', $result->passportId);
        self::assertNull($result->sdkUid);
        self::assertSame(1_798_675_200, $result->expiresAt?->getTimestamp());
    }

    public function testASessionReadKeepsTheTokensTheAnswerReturns(): void
    {
        $result = ElementaLoginResult::fromAnswer(['channelToken' => 'rotated-channel-token', 'heiToken' => '', 'passportId' => '880000000001'], self::current());

        self::assertNotNull($result);
        self::assertSame('rotated-channel-token', $result->channelToken);
        self::assertSame('current-hei-token', $result->heiToken, 'A blank token is left out');
        self::assertSame('880000000001', $result->passportId);
    }

    public function testASessionReadWithoutTokensAnywhereIsNotASession(): void
    {
        self::assertNull(ElementaLoginResult::fromAnswer([], new ElementaSession('', '', 'udid-1')));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideUnknownExpiries(): iterable
    {
        yield 'missing' => [null];
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'not a number' => ['soon'];
    }

    #[DataProvider('provideUnknownExpiries')]
    public function testAnUnknownExpiryIsNull(mixed $expireTime): void
    {
        $result = ElementaLoginResult::fromAnswer(['channelToken' => 'c', 'heiToken' => 'h', 'passportId' => 'p', 'expireTime' => $expireTime]);

        self::assertNotNull($result);
        self::assertNull($result->expiresAt);
    }

    public function testRoleWithExtParamsAsAJsonString(): void
    {
        $role = ElementaRole::fromAnswer([
            'appId' => 'silver',
            'roleUid' => 978000123456,
            'roleName' => ' Silverette ',
            'serverId' => 978,
            'serverName' => 'Europe',
            'avatarKey' => '10010001',
            'extParams' => '{"level":34,"avatarKey":"10010002","storeStatus":1}',
            'headImg' => '',
        ]);

        self::assertNotNull($role);
        self::assertSame('978000123456', $role->roleUid);
        self::assertSame('Silverette', $role->roleName);
        self::assertSame('978', $role->serverId);
        self::assertSame(34, $role->level);
        self::assertSame('10010001', $role->avatarKey, 'The avatar key of the role comes first');
    }

    public function testRoleFallsBackToTheAvatarKeyOfExtParams(): void
    {
        $role = ElementaRole::fromAnswer(['appId' => 'silver', 'roleUid' => '1', 'extParams' => ['level' => '12', 'avatarKey' => '10010002']]);

        self::assertNotNull($role);
        self::assertSame(12, $role->level, 'extParams may also come as an object');
        self::assertSame('10010002', $role->avatarKey);
    }

    /**
     * The answer uses empty strings for missing values (headImg): a blank avatarKey on the role falls back to the one
     * of extParams.
     */
    public function testABlankAvatarKeyFallsBackToTheOneOfExtParams(): void
    {
        $role = ElementaRole::fromAnswer(['appId' => 'silver', 'roleUid' => '1', 'avatarKey' => '', 'extParams' => '{"level":34,"avatarKey":"10010002"}']);

        self::assertNotNull($role);
        self::assertSame('10010002', $role->avatarKey);
    }

    public function testRoleWithBrokenExtParamsHasNoLevel(): void
    {
        $role = ElementaRole::fromAnswer(['appId' => 'silver', 'roleUid' => '1', 'roleName' => '', 'extParams' => '{level: 34']);

        self::assertNotNull($role);
        self::assertNull($role->level);
        self::assertNull($role->avatarKey);
        self::assertNull($role->roleName, 'Blank names are null');
        self::assertNull($role->serverId);
    }

    public function testARoleNeedsItsUidAndApplication(): void
    {
        self::assertNull(ElementaRole::fromAnswer(['appId' => 'silver', 'roleUid' => ' ']));
        self::assertNull(ElementaRole::fromAnswer(['roleUid' => '978000123456']));
    }

    /**
     * Values are stored in limited profile columns: names are cut, and a UID that would not fit leaves the role out
     * (a cut UID would be another profile).
     */
    public function testLongRoleValuesFitTheProfileColumns(): void
    {
        $role = ElementaRole::fromAnswer([
            'appId' => 'silver',
            'roleUid' => str_repeat('9', 50),
            'roleName' => str_repeat('é', 120),
            'serverId' => str_repeat('1', 60),
            'serverName' => str_repeat('S', 60),
            'avatarKey' => str_repeat('7', 120),
        ]);

        self::assertNotNull($role);
        self::assertSame(100, mb_strlen((string) $role->roleName));
        self::assertSame(50, strlen((string) $role->serverId));
        self::assertSame(50, strlen((string) $role->serverName));
        self::assertSame(100, strlen((string) $role->avatarKey));
        self::assertNull(ElementaRole::fromAnswer(['appId' => 'silver', 'roleUid' => str_repeat('9', 51)]));
    }

    public function testSessionOfAnAccount(): void
    {
        $account = (new ElementagamesAccount())->setChannelToken('channel-token')->setHeiToken('hei-token')->setUdid('udid-1');

        $session = ElementaSession::ofAccount($account);

        self::assertSame(['channel-token', 'hei-token', 'udid-1'], [$session->channelToken, $session->heiToken, $session->udid]);
    }
}
