<?php

namespace App\Tests\AnimeBundle\Controller;

use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Service\AnimeStorage;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Search of the cached anime list, used to pick the anime of a season folder.
 */
class ApiListAnimeSearchControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    public function testSearchAnswersTheMatchesOfTheTracker(): void
    {
        $client = $this->createClientWithoutDatabase();
        static::getContainer()->set(AnimeStorage::class, new AnimeStorage(new LibraryRoots(sys_get_temp_dir() . '/anime-api-test')));
        $calls = [];
        $repository = $this->createStub(ListAnimeRepository::class);
        $repository->method('search')->willReturnCallback(function (string $tracker, string $query) use (&$calls): array {
            $calls[] = [$tracker, $query];
            return [['id' => 61987, 'title' => 'Kusuriya no Hitorigoto 3rd Season', 'title_en' => 'The Apothecary Diaries Season 3', 'media_type' => 'tv', 'num_episodes' => 12, 'folder' => '/KusuriyaNoHitorigoto/Stagione 3', 'episode_offset' => 12]];
        });
        static::getContainer()->set(ListAnimeRepository::class, $repository);
        $this->logIn($client, $this->createUser(['ROLE_USER_ANIME']));

        $client->request('GET', self::url('anime.domain_name', '/api/anilist/list-anime/search?q=kusuriya'));

        self::assertResponseIsSuccessful();
        self::assertSame([['anilist', 'kusuriya']], $calls);
        $result = self::jsonResponse($client)['results'][0];
        self::assertSame(61987, $result['id']);
        self::assertSame('/KusuriyaNoHitorigoto/Stagione 3', $result['folder']);
    }
}
