<?php

namespace App\Tests\MangaBundle\Controller;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Repository\LibraryRepository;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\ProgressRepository;
use App\MangaBundle\Repository\SeriesMetadataRepository;
use App\MangaBundle\Repository\SeriesRepository;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use App\Tests\MangaBundle\MangaFixture;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * GET /api/dashboard over HTTP: the rows of the user who is logged in. DashboardTest covers what is in them,
 * MangaRoutesTest the role.
 */
class ApiDashboardControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    /**
     * User 42 reads the series, user 43 has read nothing.
     */
    #[TestWith([42])]
    #[TestWith([43])]
    public function testEachUserGetsTheirOwnRow(int $userId): void
    {
        $this->roles = ['ROLE_USER_MANGA' => self::role('ROLE_USER_MANGA', 'User manga', 'MangaBundle')];
        $client = $this->createClientWithoutDatabase();
        $library = MangaFixture::library(3, name: 'Manhwa');
        new \ReflectionProperty($series = new Series($library, 'Solo Leveling'), 'id')->setValue($series, 5);
        new \ReflectionProperty($part = new Part($series, 'Chapter 12.zip', PartType::Archive)->setNumber(12)->setContent(40, 1, 1), 'id')->setValue($part, 11);
        $added = new \DateTimeImmutable('2026-12-26 05:00', new \DateTimeZone('UTC'));
        static::getContainer()->set(SeriesMetadataRepository::class, $this->createStub(SeriesMetadataRepository::class));
        static::getContainer()->set('liip_imagine.cache.manager', $this->createConfiguredStub(CacheManager::class, ['isStored' => true, 'getBrowserPath' => '/manga_thumb/11']));
        static::getContainer()->set(LibraryRepository::class, $this->createConfiguredStub(LibraryRepository::class, ['findAll' => [$library]]));
        $seriesRepository = $this->createConfiguredStub(SeriesRepository::class, ['findBy' => [$series]]);
        $seriesRepository->method('findIdsToContinue')->willReturnCallback(static fn (User $user): array => $user->getId() === 42 ? [5] : []);
        static::getContainer()->set(SeriesRepository::class, $seriesRepository);
        static::getContainer()->set(PartRepository::class, $this->createConfiguredStub(PartRepository::class, [
            'findWithSeries' => [11 => $part],
            'findFirst' => [5 => $part],
            'findAdditions' => [['series' => 5, 'created' => $added, 'parts' => 1, 'volumes' => '0', 'part' => 11]],
        ]));
        static::getContainer()->set(ProgressRepository::class, $this->createConfiguredStub(ProgressRepository::class, [
            'findBySeries' => [['id' => 11, 'series' => 5, 'error' => null, 'counted' => true, 'page' => 8, 'finished' => false, 'lastRead' => new \DateTimeImmutable('2026-12-27 20:00', new \DateTimeZone('UTC'))]],
        ]));
        $user = $this->createUser(['ROLE_USER_MANGA']);
        new \ReflectionProperty($user, 'id')->setValue($user, $userId);
        $this->logIn($client, $user);

        $client->request('GET', self::url('manga.domain_name', '/api/dashboard'));

        self::assertResponseIsSuccessful();
        $answer = self::jsonResponse($client);
        $cover = $answer['libraries'][0]['items'][0]['cover_url'];
        $this->assertStringContainsString('/manga_thumb/11', $cover);
        $this->assertSame($userId === 43 ? [] : [[
            'series_id' => 5, 'library_id' => 3, 'title' => 'Solo Leveling', 'cover_url' => $cover,
            'part_id' => 11, 'label' => 'Chapter 12', 'page' => 8, 'page_count' => 40, 'last_read' => '2026-12-27T20:00:00+00:00',
        ]], $answer['continue']);
        $this->assertSame([['id' => 3, 'name' => 'Manhwa', 'items' => [[
            'series_id' => 5, 'library_id' => 3, 'title' => 'Solo Leveling', 'cover_url' => $cover,
            'parts_count' => 1, 'volumes_count' => 0, 'label' => 'Chapter 12', 'created' => '2026-12-26T05:00:00+00:00',
        ]]]], $answer['libraries']);
    }
}
