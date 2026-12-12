<?php

namespace App\Tests\GamesBundle\Service;

use App\CoreBundle\Entity\User;
use App\GryphlineBundle\Entity\GryphlineGameProfile;
use App\GryphlineBundle\Service\Pull\PullOperationTracker;
use App\GryphlineBundle\Service\Pull\PullTopicProvider;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Mercure\HubInterface;

/**
 * The pull progress topics of a game provider in the site's Mercure cookie (AbstractPullTopicProvider, through the
 * Gryphline one): one topic per profile of the user's own accounts, only with the provider's role, droppable.
 */
class PullTopicProviderTest extends TestCase
{
    /** @var list<array{dql: string, user: mixed}> */
    private array $queries = [];

    public function testTheProfilesOfTheUsersAccountsGiveTheirTopics(): void
    {
        $user = $this->user(7);

        $topics = $this->provider([3, 11])->topicsFor($user, ['ROLE_USER', 'ROLE_USER_GRYPHLINE']);

        self::assertSame([
            'https://games.test/gryphline/profiles/3/pulls/progress',
            'https://games.test/gryphline/profiles/11/pulls/progress',
        ], $topics);
        self::assertSame('SELECT p.id FROM ' . GryphlineGameProfile::class . ' p JOIN p.account a WHERE a.user = :user ORDER BY p.id ASC', $this->queries[0]['dql']);
        self::assertSame(7, $this->queries[0]['user'], 'only the accounts of the user');
        self::assertTrue($this->provider([])->canBeDropped(), 'the pulls page polls without its topic');
    }

    public function testWithoutTheProvidersRoleThereIsNoTopicAndNoQuery(): void
    {
        self::assertSame([], $this->provider([3])->topicsFor($this->user(7), ['ROLE_USER', 'ROLE_USER_HOYOVERSE']));
        self::assertSame([], $this->queries);
    }

    /**
     * @param list<int> $profileIds what the query finds
     */
    private function provider(array $profileIds): PullTopicProvider
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('createQuery')->willReturnCallback(function (string $dql) use ($profileIds): Query {
            $index = count($this->queries);
            $this->queries[] = ['dql' => $dql, 'user' => null];
            $query = $this->createStub(Query::class);
            $query->method('setParameter')->willReturnCallback(function (string $name, mixed $value) use ($query, $index): Query {
                $this->queries[$index]['user'] = $value;

                return $query;
            });
            $query->method('getSingleColumnResult')->willReturn($profileIds);

            return $query;
        });
        $tracker = new PullOperationTracker(new ArrayAdapter(), $this->createStub(HubInterface::class), 'games.test');

        return new PullTopicProvider($entityManager, $tracker, ['hoyoverse' => 'ROLE_USER_HOYOVERSE', 'gryphline' => 'ROLE_USER_GRYPHLINE']);
    }

    private function user(int $id): User
    {
        $user = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($user, $id);

        return $user;
    }
}
