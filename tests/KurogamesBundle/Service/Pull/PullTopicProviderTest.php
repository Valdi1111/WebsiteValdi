<?php

namespace App\Tests\KurogamesBundle\Service\Pull;

use App\CoreBundle\Entity\User;
use App\GamesBundle\Model\Pull\PullOperationKind;
use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Repository\KurogamesGameProfileRepository;
use App\KurogamesBundle\Service\Pull\PullOperationTracker;
use App\KurogamesBundle\Service\Pull\PullTopicProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * The Kuro Games pull progress in the site's Mercure cookie: the topic of the user (with the provider's role only),
 * and the operations of a profile published on the topic of its owner, also when nobody started them.
 */
class PullTopicProviderTest extends TestCase
{
    /** @var list<Update> */
    private array $published = [];

    public function testTheUserGetsTheirOwnTopicWithTheProvidersRole(): void
    {
        $provider = new PullTopicProvider($this->tracker(), ['kurogames' => 'ROLE_USER_KUROGAMES', 'gryphline' => 'ROLE_USER_GRYPHLINE']);

        $this->assertSame(['https://games.test/kurogames/users/7/pulls/progress'], $provider->topicsFor(self::user(7), ['ROLE_USER', 'ROLE_USER_KUROGAMES']));
        $this->assertSame([], $provider->topicsFor(self::user(7), ['ROLE_USER', 'ROLE_USER_GRYPHLINE']));
        $this->assertSame([], $provider->topicsFor(new User(), ['ROLE_USER_KUROGAMES']), 'a user not saved yet');
    }

    public function testOperationsGoToTheTopicOfTheOwnerOfTheProfile(): void
    {
        $profile = new KurogamesGameProfile();
        new KurogamesAccount()->setUser(self::user(3))->addGameProfile($profile);
        $profiles = $this->createStub(KurogamesGameProfileRepository::class);
        $profiles->method('find')->willReturnCallback(static fn (mixed $id): ?KurogamesGameProfile => 12 === (int) $id ? $profile : null);
        $tracker = $this->tracker($profiles);

        $operation = $tracker->startSyncOperation(12, null, PullOperationKind::POWERSHELL_IMPORT, ['1' => 'Featured Resonator Convene']);

        $this->assertSame(3, $operation['owner_id']);
        $this->assertSame(['https://games.test/kurogames/users/3/pulls/progress'], $this->published[0]->getTopics());
    }

    public function testAnOwnerThatCannotBeReadFallsBackToWhoStartedTheOperation(): void
    {
        $profiles = $this->createStub(KurogamesGameProfileRepository::class);
        $profiles->method('find')->willThrowException(new \RuntimeException('database gone'));

        $operation = $this->tracker($profiles)->startSyncOperation(12, 9, PullOperationKind::POWERSHELL_IMPORT, ['1' => 'Featured Resonator Convene']);

        $this->assertSame(9, $operation['owner_id']);
        $this->assertSame(['https://games.test/kurogames/users/9/pulls/progress'], $this->published[0]->getTopics());
    }

    private function tracker(?KurogamesGameProfileRepository $profiles = null): PullOperationTracker
    {
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willReturnCallback(function (Update $update): string {
            $this->published[] = $update;

            return 'urn:uuid:test';
        });

        return new PullOperationTracker(new ArrayAdapter(), $hub, 'games.test', null, null, $profiles);
    }

    private static function user(int $id): User
    {
        $user = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($user, $id);

        return $user;
    }
}
