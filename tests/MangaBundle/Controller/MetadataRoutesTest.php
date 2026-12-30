<?php

namespace App\Tests\MangaBundle\Controller;

use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Repository\PartMetadataRepository;
use App\MangaBundle\Repository\SeriesMetadataRepository;
use App\MangaBundle\Service\CoverManager;
use App\MangaBundle\Service\Live\LivePublisher;
use App\MangaBundle\Service\MetadataEditor;
use App\MangaBundle\Service\MetadataRefreshProgress;
use App\MangaBundle\Service\MetadataUpdater;
use App\MangaBundle\Service\Release\MangaBakaClient;
use App\MangaBundle\Service\SeriesView;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The routes of the metadata and of the covers through the whole stack, without a database: who may call them, what
 * their bodies become, and what an error of MangaBaka says. The services have their own tests. Library 3 has the series
 * 5 and the part 11.
 */
class MetadataRoutesTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const string SERIES = '/api/libraries/3/series/5';
    private const string PART = '/api/libraries/3/parts/11';

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->files, is_file(...)));
        parent::tearDown();
    }

    public function testAReaderOnlyReadsWhatIsWrittenOfAPart(): void
    {
        $client = $this->client('ROLE_USER_MANGA');
        static::getContainer()->set(PartMetadataRepository::class, $this->createStub(PartMetadataRepository::class));

        foreach ([
            ['GET', '/api/metadata/search?q=a'],
            ['GET', '/api/libraries/3/metadata/refresh'],
            ['POST', '/api/libraries/3/metadata/refresh'],
            ['PUT', self::SERIES . '/match'],
            ['PUT', self::SERIES . '/metadata'],
            ['PUT', self::PART . '/metadata'],
            ...array_merge(...array_map(static fn (string $path): array => [['GET', "$path/covers"], ['PUT', "$path/cover"], ['POST', "$path/cover"], ['DELETE', "$path/cover"]], [self::SERIES, self::PART])),
        ] as [$method, $path]) {
            $client->jsonRequest($method, self::url('manga.domain_name', $path));
            $this->assertSame(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode(), "$method $path");
        }

        $client->request('GET', self::url('manga.domain_name', self::PART . '/metadata'));
        self::assertResponseIsSuccessful();
        $this->assertSame(['description' => null, 'release_date' => null, 'isbn' => null, 'locked' => []], self::jsonResponse($client));
    }

    public function testASearch(): void
    {
        $client = $this->client('ROLE_ADMIN_MANGA');
        $this->mangaBaka(new MockResponse((string) file_get_contents(__DIR__ . '/../Fixtures/mangabaka/search.json')));

        $client->request('GET', self::url('manga.domain_name', '/api/metadata/search?q=Solo'));

        $results = self::jsonResponse($client)['results'];
        $this->assertSame(['Solo Leveling', 'Solo Leveling: Ragnarok'], array_column($results, 'title'));
        $this->assertStringStartsWith('https://cdn.mangabaka.org/plain/w180/', $results[0]['cover_url']);
        $this->assertStringEndsWith('.jpg', $results[0]['cover_url']);
        unset($results[0]['cover_url'], $results[0]['description']);
        $this->assertSame([
            'id' => 3397, 'title' => 'Solo Leveling', 'native_title' => '나 혼자만 레벨업', 'type' => 'manhwa', 'status' => 'completed', 'year' => 2018,
            'total_chapters' => 201, 'authors' => ['Chu-Gong'], 'url' => 'https://mangabaka.org/3397',
        ], $results[0]);
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function uselessAnswers(): iterable
    {
        yield 'unreachable' => [new MockResponse('', ['error' => 'Host unreachable'])];
        yield 'an error' => [new MockResponse('', ['http_code' => 500])];
        yield 'another shape' => [new JsonMockResponse(['results' => []])];
    }

    #[DataProvider('uselessAnswers')]
    public function testMangaBakaDoesNotAnswer(MockResponse $answer): void
    {
        $client = $this->client('ROLE_ADMIN_MANGA');
        $this->mangaBaka($answer);

        $client->request('GET', self::url('manga.domain_name', '/api/metadata/search?q=Solo'));

        self::assertResponseStatusCodeSame(Response::HTTP_SERVICE_UNAVAILABLE);
        $this->assertSame('MangaBaka does not answer as it should: try again later.', self::jsonResponse($client)['detail']);
    }

    /**
     * With the client as it is configured: a page does not wait for the hour that MangaBaka asks for.
     */
    public function testTooManyRequests(): void
    {
        $client = $this->client('ROLE_ADMIN_MANGA');
        $asked = 0;
        static::getContainer()->set('http_client.transport', new MockHttpClient(static function () use (&$asked): MockResponse {
            ++$asked;

            return new MockResponse('', ['http_code' => 429, 'response_headers' => ['retry-after' => '3600']]);
        }));

        $client->request('GET', self::url('manga.domain_name', '/api/metadata/search?q=Solo'));

        self::assertResponseStatusCodeSame(Response::HTTP_SERVICE_UNAVAILABLE);
        $this->assertSame(1, $asked);
    }

    public function testAnEmptySearch(): void
    {
        $client = $this->client('ROLE_ADMIN_MANGA');

        $client->request('GET', self::url('manga.domain_name', '/api/metadata/search?q=%20'));

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testTheMatch(): void
    {
        $client = $this->client('ROLE_ADMIN_MANGA');
        $updater = $this->createMock(MetadataUpdater::class);
        $updater->expects($this->once())->method('update')->with(self::anything(), 1995, false, true)->willReturn(true);
        $updater->expects($this->once())->method('unmatch');
        static::getContainer()->set(MetadataUpdater::class, $updater);

        foreach ([1995, null] as $id) {
            $client->jsonRequest('PUT', self::url('manga.domain_name', self::SERIES . '/match'), ['mangabaka_id' => $id]);
            self::assertResponseIsSuccessful();
            $this->assertSame(['detail' => 'of series 5'], self::jsonResponse($client));
        }

        foreach ([0, 'a'] as $id) {
            $client->jsonRequest('PUT', self::url('manga.domain_name', self::SERIES . '/match'), ['mangabaka_id' => $id]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function wrongMetadata(): iterable
    {
        yield 'a status that is none' => [self::SERIES, ['status' => 'read']];
        yield 'a year' => [self::SERIES, ['year' => 20]];
        yield 'a name that is no text' => [self::SERIES, ['authors' => [['a']]]];
        yield 'a date' => [self::PART, ['release_date' => '2021-02-30']];
        yield 'locks' => [self::PART, ['locked' => [1]]];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('wrongMetadata')]
    public function testMetadataThatAreNotSaved(string $path, array $body): void
    {
        $client = $this->client('ROLE_ADMIN_MANGA');
        $editor = $this->createMock(MetadataEditor::class);
        $editor->expects($this->never())->method(self::anything());
        static::getContainer()->set(MetadataEditor::class, $editor);

        $client->jsonRequest('PUT', self::url('manga.domain_name', "$path/metadata"), $body);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testTheRefresh(): void
    {
        $client = $this->client('ROLE_ADMIN_MANGA');
        static::getContainer()->set(LivePublisher::class, $this->createStub(LivePublisher::class));
        static::getContainer()->get('manga.scan.cache')->clear();
        $url = self::url('manga.domain_name', '/api/libraries/3/metadata/refresh');
        $repository = $this->createStub(SeriesMetadataRepository::class);
        $repository->method('findSeriesIds')->willReturn([5, 6]);
        static::getContainer()->set(SeriesMetadataRepository::class, $repository);

        $client->request('GET', $url);
        $this->assertSame(['refresh' => null], self::jsonResponse($client));

        $client->jsonRequest('POST', $url, ['replace_locked' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);
        $refresh = self::jsonResponse($client)['refresh'];
        $this->assertSame(['status' => 'queued', 'total' => 2, 'processed' => 0, 'errors' => [], 'unmatched' => [], 'error' => null], array_replace(['status' => 0, 'total' => 0], array_diff_key($refresh, ['id' => 0])));
        $this->assertTrue(static::getContainer()->get(MetadataRefreshProgress::class)->of(MangaFixture::library(3))->get()['work'][0]['replace_locked']);

        $client->request('GET', $url);
        $this->assertSame(['refresh' => $refresh], self::jsonResponse($client));

        $client->jsonRequest('POST', $url, ['series' => ['a']]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testTheCovers(): void
    {
        $client = $this->client('ROLE_ADMIN_MANGA');
        $covers = $this->createMock(CoverManager::class);
        $covers->method('all')->willReturn([['id' => 1, 'url' => 'https://…', 'label' => 'Volume 1']]);
        $covers->expects($this->exactly(2))->method('choose')->with(self::anything(), 1);
        $covers->expects($this->exactly(2))->method('upload')->with(self::anything(), 'image');
        $covers->expects($this->exactly(2))->method('reset');
        static::getContainer()->set(CoverManager::class, $covers);

        foreach ([self::SERIES, self::PART] as $path) {
            $client->request('GET', self::url('manga.domain_name', "$path/covers"));
            $this->assertSame(['Volume 1'], array_column(self::jsonResponse($client)['covers'], 'label'));

            $client->jsonRequest('PUT', self::url('manga.domain_name', "$path/cover"), ['cover' => 1]);
            $this->assertSame(['detail' => 'of series 5'], self::jsonResponse($client));

            $client->request('POST', self::url('manga.domain_name', "$path/cover"), files: ['file' => $this->upload('image')]);
            $this->assertSame(['detail' => 'of series 5'], self::jsonResponse($client));

            $client->request('DELETE', self::url('manga.domain_name', "$path/cover"));
            $this->assertSame(['detail' => 'of series 5'], self::jsonResponse($client));
        }
    }

    public function testAnUploadThatIsRefused(): void
    {
        $client = $this->client('ROLE_ADMIN_MANGA');
        $url = self::url('manga.domain_name', self::SERIES . '/cover');

        foreach ([
            'Choose an image to upload.' => [],
            'Choose an image to upload. ' => ['file' => [$this->upload('image')]],
            'The image is too large: 10 MB at most.' => ['file' => $this->upload(str_repeat('a', 10 * 1024 * 1024 + 1))],
            'The image is too large: 10 MB at most. ' => ['file' => $this->upload('', UPLOAD_ERR_INI_SIZE)],
            'The cover must be a JPEG, PNG or WebP image.' => ['file' => $this->upload('text')],
        ] as $message => $files) {
            $client->request('POST', $url, files: $files);

            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
            $this->assertSame(trim($message), self::jsonResponse($client)['detail']);
        }
    }

    private function upload(string $content, int $error = UPLOAD_ERR_OK): UploadedFile
    {
        file_put_contents($this->files[] = $file = (string) tempnam(sys_get_temp_dir(), 'manga-cover'), $content);

        return new UploadedFile($file, 'cover.jpg', error: $error, test: true);
    }

    private function mangaBaka(MockResponse $answer): void
    {
        static::getContainer()->set(MangaBakaClient::class, new MangaBakaClient(new MockHttpClient($answer, 'https://api.mangabaka.org'), new MockClock(), new RequestStack()));
    }

    private function client(string $role): KernelBrowser
    {
        $user = self::role('ROLE_USER_MANGA', 'User manga', 'MangaBundle');
        $this->roles = ['ROLE_USER_MANGA' => $user, 'ROLE_ADMIN_MANGA' => self::role('ROLE_ADMIN_MANGA', 'Admin manga', 'MangaBundle', $user)];
        $client = $this->createClientWithoutDatabase();
        $this->logIn($client, $this->createUser([$role]));
        $view = $this->createStub(SeriesView::class);
        $view->method('detail')->willReturnCallback(static fn (object $user, Series $series): array => ['detail' => 'of series ' . $series->getId()]);
        static::getContainer()->set(SeriesView::class, $view);
        // At each request: Doctrine is reset before
        static::getContainer()->get('event_dispatcher')->addListener(KernelEvents::REQUEST, static function (RequestEvent $event): void {
            if (!$event->isMainRequest()) {
                return;
            }
            $library = MangaFixture::library(3);
            $series = new Series($library, 'A');
            foreach ([[$library, 3], [$series, 5], [new Part($series, 'v01.cbz', PartType::Archive), 11]] as [$entity, $id]) {
                new \ReflectionProperty($entity, 'id')->setValue($entity, $id);
                static::getContainer()->get('doctrine')->getManager()->getUnitOfWork()->registerManaged($entity, ['id' => $id], []);
            }
        }, 1000);

        return $client;
    }
}
