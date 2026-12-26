<?php

namespace App\Tests\AnimeBundle\Controller;

use App\AnimeBundle\Service\Library\LibraryRoots;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The page of the anime app: what it tells the menu.
 */
class IndexControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    /**
     * @return iterable<string, array{?string, list<string>}> folder of the films library, keys given to the page
     */
    public static function filmFolders(): iterable
    {
        yield 'no films library' => [null, ['series']];
        yield 'left empty' => ['', ['series']];
        yield 'with a films library' => ['/some secret place/Anime Film', ['series', 'films']];
    }

    /**
     * @param list<string> $keys
     */
    #[DataProvider('filmFolders')]
    public function testThePageKnowsTheLibrariesByKeyAndNeverByPath(?string $filmFolder, array $keys): void
    {
        $client = $this->createClientWithoutDatabase();
        static::getContainer()->set(LibraryRoots::class, new LibraryRoots('/some secret place/Anime', $filmFolder));
        $this->logIn($client, $this->createUser(['ROLE_USER', 'ROLE_USER_ANIME']));

        $crawler = $client->request('GET', self::url('anime.domain_name', '/files/films'));

        self::assertResponseIsSuccessful();
        self::assertSame($keys, json_decode((string) $crawler->filter('#root')->attr('data-libraries'), true));
        self::assertStringNotContainsString('some secret place', (string) $client->getResponse()->getContent());
    }
}
