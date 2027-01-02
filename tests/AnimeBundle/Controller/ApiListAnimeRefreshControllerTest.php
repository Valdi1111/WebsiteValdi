<?php

namespace App\Tests\AnimeBundle\Controller;

use App\AnimeBundle\Service\Tracker\ListRefreshProgress;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * "Sync" of List Anime: a refresh of the cached list on the worker, one at a time.
 */
class ApiListAnimeRefreshControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    public function testASecondClickAnswersTheRefreshThatWaits(): void
    {
        $client = $this->client(['ROLE_USER_ANIME', 'ROLE_ADMIN_ANIME']);

        $client->request('POST', self::url('anime.domain_name', '/api/anilist/list-anime/refresh'));

        self::assertResponseStatusCodeSame(202);
        $refresh = self::jsonResponse($client)['refresh'];
        self::assertSame('queued', $refresh['status']);
        self::assertCount(1, static::getContainer()->get('messenger.transport.operations_async')->getSent());

        $client->request('POST', self::url('anime.domain_name', '/api/anilist/list-anime/refresh'));

        self::assertSame($refresh, self::jsonResponse($client)['refresh']);
        // The transport is emptied before each request
        self::assertSame([], static::getContainer()->get('messenger.transport.operations_async')->getSent());
    }

    public function testOnlyAdmins(): void
    {
        $client = $this->client(['ROLE_USER_ANIME']);

        $client->request('POST', self::url('anime.domain_name', '/api/anilist/list-anime/refresh'));

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @param list<string> $roles
     */
    private function client(array $roles): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        static::getContainer()->set(ListRefreshProgress::class, new ListRefreshProgress(new ArrayAdapter()));
        $this->logIn($client, $this->createUser($roles));

        return $client;
    }
}
