<?php

namespace App\Tests\AnimeBundle\Controller;

use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Exception\LibraryFixConflictException;
use App\AnimeBundle\Model\Library\RelinkPlan;
use App\AnimeBundle\Service\AnimeStorage;
use App\AnimeBundle\Service\Library\LibraryRelinker;
use App\AnimeBundle\Service\Library\LibraryRemovedMarks;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The library fix routes through the whole stack: roles, validation, fingerprint and the 409 with the new preview.
 */
class ApiLibraryFixesControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private LibraryRelinker $relinker;
    private LibraryRemovedMarks $marks;

    public function testRelinkPreviewAnswersThePlan(): void
    {
        $client = $this->client();
        $this->relinker->method('preview')->willReturn(new RelinkPlan([], [], [], 'abc'));

        $this->post($client, '/api/library-check/relink/preview', ['rows' => [['download_id' => 1, 'folder' => '/Show/Stagione 1', 'file' => 'Show_Ep_13.mp4']]]);

        self::assertResponseIsSuccessful();
        self::assertSame('abc', self::jsonResponse($client)['fingerprint']);
    }

    public function testRelinkNeedsTheFingerprintAndAnswersTheNewPreviewOnAConflict(): void
    {
        $client = $this->client();
        $this->relinker->method('execute')->willThrowException(new LibraryFixConflictException('The files or the downloads changed since the preview: check the new preview.', ['fingerprint' => 'new']));
        $rows = ['rows' => [['download_id' => 1, 'folder' => '/Show/Stagione 1', 'file' => 'Show_Ep_13.mp4']]];

        $this->post($client, '/api/library-check/relink', $rows);
        self::assertResponseStatusCodeSame(400);

        $this->post($client, '/api/library-check/relink', $rows + ['fingerprint' => 'old']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('new', self::jsonResponse($client)['preview']['fingerprint']);
    }

    public function testInvalidBodiesAreRefused(): void
    {
        $client = $this->client();

        $this->post($client, '/api/library-check/relink/preview', ['rows' => [['download_id' => 'x', 'folder' => '/Show']]]);
        self::assertResponseStatusCodeSame(422);

        $this->post($client, '/api/library-check/removed/preview', ['action' => 'delete', 'ids' => [1]]);
        self::assertResponseStatusCodeSame(422);
    }

    public function testOnlyAdminsFixTheLibrary(): void
    {
        $client = $this->client(['ROLE_USER_ANIME']);

        $this->post($client, '/api/library-check/removed/preview', ['action' => 'mark', 'ids' => [1]]);
        self::assertResponseStatusCodeSame(403);

        $client->request('GET', self::url('anime.domain_name', '/api/library-check/unowned-files?folder=/Show'));
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @param list<string> $roles
     */
    private function client(array $roles = ['ROLE_USER_ANIME', 'ROLE_ADMIN_ANIME']): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        $this->relinker = $this->createStub(LibraryRelinker::class);
        $this->marks = $this->createStub(LibraryRemovedMarks::class);
        static::getContainer()->set(LibraryRelinker::class, $this->relinker);
        static::getContainer()->set(LibraryRemovedMarks::class, $this->marks);
        // The test environment has no library folder
        static::getContainer()->set(AnimeStorage::class, new AnimeStorage(new LibraryRoots(sys_get_temp_dir() . '/anime-api-test')));
        $this->logIn($client, $this->createUser($roles));

        return $client;
    }

    private function post(KernelBrowser $client, string $path, array $body): void
    {
        $client->request('POST', self::url('anime.domain_name', $path), server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($body));
    }
}
