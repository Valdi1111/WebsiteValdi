<?php

namespace App\Tests\AnimeBundle\Controller;

use App\AnimeBundle\Service\Library\LibraryRoots;
use App\CoreBundle\Service\FileManager\FileTags;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use App\Tests\CoreBundle\InMemoryFileTagRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * GET /api/file-roots: the libraries the file manager pages can browse.
 */
class ApiFileRootsControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/anime-file-roots-' . bin2hex(random_bytes(4));
        (new Filesystem())->mkdir($this->tempDir . '/Anime');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        (new Filesystem())->remove($this->tempDir);
    }

    /**
     * @param list<string> $roles
     */
    private function client(string $seriesFolder, ?string $filmFolder, array $roles = ['ROLE_USER', 'ROLE_USER_ANIME']): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        static::getContainer()->set(LibraryRoots::class, new LibraryRoots($seriesFolder, $filmFolder));
        static::getContainer()->set(FileTags::class, new InMemoryFileTagRepository()->service());
        $this->logIn($client, $this->createUser($roles));

        return $client;
    }

    /**
     * @return array<mixed>
     */
    private function roots(KernelBrowser $client): array
    {
        $client->request('GET', self::url('anime.domain_name', '/api/file-roots'));
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(basename($this->tempDir), (string) $client->getResponse()->getContent(), 'No path of the server.');

        return self::jsonResponse($client);
    }

    public function testWithoutAFilmsLibraryThereIsOnlyTheSeriesOne(): void
    {
        self::assertSame([['key' => 'series', 'available' => true]], $this->roots($this->client($this->tempDir . '/Anime', '')));
    }

    public function testTheFilmsLibraryIsListedWhenItIsConfigured(): void
    {
        (new Filesystem())->mkdir($this->tempDir . '/Anime Film');

        self::assertSame(
            [['key' => 'series', 'available' => true], ['key' => 'films', 'available' => true]],
            $this->roots($this->client($this->tempDir . '/Anime', $this->tempDir . '/Anime Film')),
        );
    }

    public function testALibraryWithoutItsFolderIsNotAvailableAndIsNotCreated(): void
    {
        $client = $this->client($this->tempDir . '/Anime', $this->tempDir . '/Anime Film');
        self::assertSame([['key' => 'series', 'available' => true], ['key' => 'films', 'available' => false]], $this->roots($client));
        self::assertDirectoryDoesNotExist($this->tempDir . '/Anime Film');

        // The answer is of this moment: the disk is mounted, then the other one is not
        (new Filesystem())->rename($this->tempDir . '/Anime', $this->tempDir . '/Anime Film');
        self::assertSame([['key' => 'series', 'available' => false], ['key' => 'films', 'available' => true]], $this->roots($client));
    }

    public function testALibraryThatCannotBeReadIsNotAvailable(): void
    {
        $films = $this->tempDir . '/Anime Film';
        (new Filesystem())->mkdir($films);
        $client = $this->client($this->tempDir . '/Anime', $films);

        chmod($films, 0);
        try {
            clearstatcache();
            if (is_readable($films)) {
                self::markTestSkipped('This user reads every folder.');
            }
            self::assertSame([['key' => 'series', 'available' => true], ['key' => 'films', 'available' => false]], $this->roots($client));
        } finally {
            // Or the folder could not be removed afterwards
            chmod($films, 0775);
        }
    }

    public function testEveryListedLibraryHasItsFileManager(): void
    {
        (new Filesystem())->dumpFile($this->tempDir . '/Anime Film/A Film (2020)/film.mp4', 'film');
        $client = $this->client($this->tempDir . '/Anime', $this->tempDir . '/Anime Film');

        // What the page asks after choosing the films
        $client->request('GET', self::url('anime.domain_name', '/api/film-files/files'), ['id' => '/A Film (2020)/']);
        self::assertResponseIsSuccessful();
        self::assertSame(['/A Film (2020)/film.mp4'], array_column(self::jsonResponse($client), 'id'));
    }

    public function testOnlyTheUsersOfTheAnimeSite(): void
    {
        $client = $this->client($this->tempDir . '/Anime', '', ['ROLE_USER', 'ROLE_USER_BOOKS']);
        $client->request('GET', self::url('anime.domain_name', '/api/file-roots'));

        self::assertResponseStatusCodeSame(403);
    }
}
