<?php

namespace App\Tests\AnimeBundle\Controller;

use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Model\Library\LibraryCheckReport;
use App\AnimeBundle\Model\Library\LibraryCheckStatus;
use App\AnimeBundle\Service\AnimeStorage;
use App\AnimeBundle\Service\Library\AnimeLibraryChecker;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The library check route: only for anime admins (it shows library paths), answers the report.
 */
class ApiLibraryCheckControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    public function testAnswersTheReport(): void
    {
        $client = $this->client();

        $client->request('GET', self::url('anime.domain_name', '/api/library-check'));

        self::assertResponseIsSuccessful();
        $report = self::jsonResponse($client);
        self::assertSame('library_unreachable', $report['status']);
        self::assertSame('The library folder /x is empty: is the disk mounted?', $report['message']);
        self::assertSame(0, $report['counts']['moved']);
        self::assertSame([], $report['series']);
    }

    public function testOnlyAdminsRunTheCheck(): void
    {
        $client = $this->client(['ROLE_USER_ANIME']);

        $client->request('GET', self::url('anime.domain_name', '/api/library-check'));

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @param list<string> $roles
     */
    private function client(array $roles = ['ROLE_USER_ANIME', 'ROLE_ADMIN_ANIME']): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        $checker = $this->createStub(AnimeLibraryChecker::class);
        $checker->method('check')->willReturn(new LibraryCheckReport(LibraryCheckStatus::library_unreachable, 'The library folder /x is empty: is the disk mounted?', new \DateTimeImmutable(), 3));
        static::getContainer()->set(AnimeLibraryChecker::class, $checker);
        // The test environment has no library folder
        static::getContainer()->set(AnimeStorage::class, new AnimeStorage(new LibraryRoots(sys_get_temp_dir() . '/anime-api-test')));
        $this->logIn($client, $this->createUser($roles));

        return $client;
    }
}
