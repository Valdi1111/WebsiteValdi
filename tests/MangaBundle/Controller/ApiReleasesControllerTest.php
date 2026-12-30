<?php

namespace App\Tests\MangaBundle\Controller;

use App\MangaBundle\Service\Release\ReleaseCheckProgress;
use App\MangaBundle\Service\SeriesView;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\HttpFoundation\Response;

/**
 * The volumes to come, and one check for new volumes queued at a time. MangaRoutesTest covers the roles.
 */
class ApiReleasesControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    public function testTheUpcomingVolumesAndTheCheck(): void
    {
        $client = $this->createClientWithoutDatabase();
        $upcoming = [['title' => 'Volume 3', 'date' => '2027-03-02', 'series' => ['id' => 6, 'library_id' => 1, 'title' => 'Solo Leveling']]];
        static::getContainer()->set(SeriesView::class, $this->createConfiguredStub(SeriesView::class, ['upcomingVolumes' => $upcoming]));
        $progress = new ReleaseCheckProgress(new ArrayAdapter());
        static::getContainer()->set(ReleaseCheckProgress::class, $progress);
        $this->logIn($client, $this->createUser(['ROLE_USER_MANGA', 'ROLE_ADMIN_MANGA']));
        $request = function (string $method, string $path) use ($client): array {
            $client->request($method, self::url('manga.domain_name', $path));
            self::assertResponseIsSuccessful();

            return self::jsonResponse($client);
        };

        $this->assertSame(['upcoming_volumes' => $upcoming], $request('GET', '/api/releases'));
        $this->assertSame(['check' => null], $request('GET', '/api/releases/check'));

        $check = $request('POST', '/api/releases/check')['check'];
        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);
        $this->assertSame('queued', $check['status']);
        $queued = static::getContainer()->get('messenger.transport.library_async')->getSent();
        $this->assertCount(1, $queued);
        $this->assertEquals(new RunCommandMessage('manga:releases:check', throwOnFailure: false), $queued[0]->getMessage());

        $this->assertSame($check['id'], $request('POST', '/api/releases/check')['check']['id']);
        // The transport is emptied before each request
        $this->assertSame([], static::getContainer()->get('messenger.transport.library_async')->getSent(), 'Only one waits');
    }
}
