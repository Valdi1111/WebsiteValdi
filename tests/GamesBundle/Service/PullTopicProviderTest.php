<?php

namespace App\Tests\GamesBundle\Service;

use App\CoreBundle\Entity\User;
use App\GryphlineBundle\Service\Pull\PullOperationTracker;
use App\GryphlineBundle\Service\Pull\PullTopicProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Mercure\HubInterface;

/**
 * The pull progress topic of a game provider in the site's Mercure cookie (AbstractPullTopicProvider, through the
 * Gryphline one): the user's own topic, one whatever the number of profiles, only with the provider's role.
 */
class PullTopicProviderTest extends TestCase
{
    public function testTheUserGetsTheirOwnTopic(): void
    {
        self::assertSame(['https://games.test/gryphline/users/7/pulls/progress'], $this->provider()->topicsFor($this->user(7), ['ROLE_USER', 'ROLE_USER_GRYPHLINE']));
    }

    public function testWithoutTheProvidersRoleThereIsNoTopic(): void
    {
        self::assertSame([], $this->provider()->topicsFor($this->user(7), ['ROLE_USER', 'ROLE_USER_HOYOVERSE']));
        self::assertSame([], $this->provider()->topicsFor(new User(), ['ROLE_USER_GRYPHLINE']), 'a user not saved yet');
    }

    private function provider(): PullTopicProvider
    {
        $tracker = new PullOperationTracker(new ArrayAdapter(), $this->createStub(HubInterface::class), 'games.test');

        return new PullTopicProvider($tracker, ['hoyoverse' => 'ROLE_USER_HOYOVERSE', 'gryphline' => 'ROLE_USER_GRYPHLINE']);
    }

    private function user(int $id): User
    {
        $user = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($user, $id);

        return $user;
    }
}
