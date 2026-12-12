<?php

namespace App\Tests\GamesBundle\Service;

use App\CoreBundle\Entity\User;
use App\GamesBundle\Model\Pull\PullOperationKind;
use App\GryphlineBundle\Entity\GryphlineAccount;
use App\GryphlineBundle\Entity\GryphlineGameProfile;
use App\GryphlineBundle\Repository\GryphlineGameProfileRepository;
use App\GryphlineBundle\Service\Pull\PullOperationTracker as GryphlinePullOperationTracker;
use App\HoyoverseBundle\Service\Pull\PullOperationTracker as HoyoversePullOperationTracker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * The Mercure topic of the pull operations: one per user and provider (the site's cookie keeps the same size whatever
 * the number of profiles), namespaced by provider on the shared games host, and always the topic of the owner of the
 * profile, also for a scheduled sync that no user started.
 */
class PullOperationTrackerTopicTest extends TestCase
{
    /** @var list<Update> */
    private array $published = [];

    public function testTheSameUserHasADistinctTopicPerProvider(): void
    {
        $hub = $this->createStub(HubInterface::class);
        $hoyoverse = new HoyoversePullOperationTracker(new ArrayAdapter(), $hub, 'games.example.test');
        $gryphline = new GryphlinePullOperationTracker(new ArrayAdapter(), $hub, 'games.example.test');

        $this->assertSame('https://games.example.test/hoyoverse/users/1/pulls/progress', $hoyoverse->getUserTopic(1));
        $this->assertSame('https://games.example.test/gryphline/users/1/pulls/progress', $gryphline->getUserTopic(1));
    }

    public function testFallsBackToLocalGamesDomainWhenNotConfigured(): void
    {
        $tracker = new GryphlinePullOperationTracker(new ArrayAdapter(), $this->createStub(HubInterface::class), null);

        $this->assertSame('https://games.local/gryphline/users/7/pulls/progress', $tracker->getUserTopic(7));
    }

    public function testUpdatesGoToTheOwnerOfTheProfileAlsoForAScheduledSync(): void
    {
        // A nightly sync starts without a user: the owner comes from the profile's account
        $tracker = $this->tracker(profileId: 12, ownerId: 5);

        $operation = $tracker->startSyncOperation(12, null, PullOperationKind::AUTO_SYNC, ['char' => 'Character']);
        $tracker->recordSyncBannerPage($operation['id'], 'char', 3, 0, true, 'Character');

        $this->assertSame(5, $operation['owner_id']);
        $this->assertCount(2, $this->published);
        foreach ($this->published as $update) {
            $this->assertSame(['https://games.test/gryphline/users/5/pulls/progress'], $update->getTopics());
            $this->assertTrue($update->isPrivate());
        }
        $this->assertSame(12, json_decode($this->published[0]->getData(), true)['operation']['profile_id'], 'the page keeps the updates of its profile');
    }

    public function testAnOperationWithoutKnownOwnerIsNotPublished(): void
    {
        // The pages read it when they poll
        $tracker = $this->tracker(profileId: 12, ownerId: null);

        $operation = $tracker->startSyncOperation(13, null, PullOperationKind::AUTO_SYNC, ['char' => 'Character']);

        $this->assertNull($operation['owner_id']);
        $this->assertSame([], $this->published);
        $this->assertSame($operation['id'], $tracker->getOperation($operation['id'])['id']);
    }

    public function testAnOperationStartedBeforeTheOwnerWasRecordedGoesToWhoStartedIt(): void
    {
        // Cached by the previous version (up to an hour): no owner_id
        $cache = new ArrayAdapter();
        $tracker = $this->tracker(profileId: 12, ownerId: 5, cache: $cache);
        $operation = $tracker->startSyncOperation(12, 9, PullOperationKind::STOKEN_SYNC, ['char' => 'Character']);
        $item = $cache->getItem('pull_op_' . $operation['id']);
        $old = $item->get();
        unset($old['owner_id']);
        $cache->save($item->set($old));
        $this->published = [];

        $tracker->recordSyncBannerPage($operation['id'], 'char', 3, 0, true, 'Character');

        $this->assertSame(['https://games.test/gryphline/users/9/pulls/progress'], $this->published[0]->getTopics());
    }

    public function testAnOwnerThatCannotBeReadNeverStopsTheOperation(): void
    {
        $profiles = $this->createStub(GryphlineGameProfileRepository::class);
        $profiles->method('find')->willThrowException(new \RuntimeException('The EntityManager is closed.'));
        $tracker = new GryphlinePullOperationTracker(new ArrayAdapter(), $this->createStub(HubInterface::class), 'games.test', null, $profiles);

        $operation = $tracker->startSyncOperation(12, 9, PullOperationKind::STOKEN_SYNC, ['char' => 'Character']);

        $this->assertSame(9, $operation['owner_id'], 'who started it stands for the owner');
    }

    private function tracker(int $profileId, ?int $ownerId, ?ArrayAdapter $cache = null): GryphlinePullOperationTracker
    {
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willReturnCallback(function (Update $update): string {
            $this->published[] = $update;

            return 'urn:uuid:test';
        });

        $profile = new GryphlineGameProfile();
        if ($ownerId !== null) {
            $owner = new User();
            new \ReflectionProperty(User::class, 'id')->setValue($owner, $ownerId);
            $profile->setAccount(new GryphlineAccount()->setUser($owner));
        }
        $profiles = $this->createStub(GryphlineGameProfileRepository::class);
        $profiles->method('find')->willReturnCallback(static fn(mixed $id): ?GryphlineGameProfile => (int) $id === $profileId ? $profile : null);

        return new GryphlinePullOperationTracker($cache ?? new ArrayAdapter(), $hub, 'games.test', null, $profiles);
    }
}
