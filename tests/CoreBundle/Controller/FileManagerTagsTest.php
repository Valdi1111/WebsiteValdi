<?php

namespace App\Tests\CoreBundle\Controller;

use App\CoreBundle\Entity\FileTag;
use App\CoreBundle\Model\FileManager\FileTagColor;
use App\CoreBundle\Repository\OpenedFileRepository;
use App\CoreBundle\Service\Activity\ActivityLog;
use App\CoreBundle\Service\Activity\ActivityPublisher;
use App\CoreBundle\Service\FileManager\FileTags;
use App\Tests\CoreBundle\InMemoryFileTagRepository;
use App\Tests\CoreBundle\InMemoryOpenedFileRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mercure\HubInterface;

/**
 * FileTagsTrait, and the tags in the other answers of the file manager, through HTTP on the videos host. The paths and
 * the roles are tried by FileManagerConfinementTest.
 */
class FileManagerTagsTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const string ENV = 'VIDEOS_BASE_FOLDER';

    private string $root;
    private KernelBrowser $client;
    private InMemoryFileTagRepository $tags;

    /** @var array{server: mixed, env: mixed} */
    private array $previousEnv;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/file-manager-tags-' . bin2hex(random_bytes(4));
        $this->previousEnv = ['server' => $_SERVER[self::ENV] ?? null, 'env' => $_ENV[self::ENV] ?? null];
        $_SERVER[self::ENV] = $_ENV[self::ENV] = $this->root;
        foreach (['/a.mkv', '/show/01.mkv', '/show/extra/03.mkv', '/show 2/01.mkv'] as $file) {
            (new Filesystem())->dumpFile($this->root . $file, 'video');
        }

        $this->client = $this->createClientWithoutDatabase();
        $container = static::getContainer();
        $container->set(OpenedFileRepository::class, new InMemoryOpenedFileRepository());
        $this->tags = new InMemoryFileTagRepository();
        $container->set(FileTags::class, $this->tags->service());
        $container->set(ActivityPublisher::class, new ActivityPublisher($container->get(ActivityLog::class), $this->createStub(HubInterface::class), new Clock(), new NullLogger()));
        $this->logIn($this->client, $this->createUser(['ROLE_USER', 'ROLE_USER_VIDEOS', 'ROLE_ADMIN_VIDEOS']));
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        (new Filesystem())->remove($this->root);
        foreach (['server' => '_SERVER', 'env' => '_ENV'] as $key => $global) {
            if ($this->previousEnv[$key] === null) {
                unset($GLOBALS[$global][self::ENV]);
            } else {
                $GLOBALS[$global][self::ENV] = $this->previousEnv[$key];
            }
        }
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<mixed>
     */
    private function get(string $route, array $values = []): array
    {
        $this->client->request('GET', self::url('videos.domain_name', '/api/files' . $route), $values);
        self::assertResponseIsSuccessful();

        return self::jsonResponse($this->client);
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<mixed>
     */
    private function post(string $route, array $values, int $status = 200): array
    {
        $this->client->jsonRequest('POST', self::url('videos.domain_name', '/api/files' . $route), $values);
        self::assertResponseStatusCodeSame($status);

        return self::jsonResponse($this->client);
    }

    /**
     * @param list<string> $files
     */
    private function tag(array $files, string ...$names): void
    {
        $this->post('/tags/change', ['files' => $files, 'add' => $names]);
    }

    /**
     * @param array<mixed> $entries
     *
     * @return array<string, list<int>>
     */
    private static function tagsById(array $entries): array
    {
        return array_column($entries, 'tags', 'id');
    }

    public function testATagIsMadeWhenAFileGetsIt(): void
    {
        self::assertSame([], $this->get('/tags'));

        $answer = $this->post('/tags/change', ['files' => ['/a.mkv', '/show/'], 'add' => ['To watch', '  Dubbed   in  Italian ']]);

        self::assertSame([
            ['id' => 2, 'name' => 'Dubbed in Italian', 'color' => 'green', 'count' => 2],
            ['id' => 1, 'name' => 'To watch', 'color' => 'blue', 'count' => 2],
        ], $answer['tags']);
        self::assertSame([['key' => '/a.mkv', 'tags' => [1, 2]], ['key' => '/show', 'tags' => [1, 2]]], $answer['files']);
        self::assertSame($answer['tags'], $this->get('/tags'));
    }

    public function testATagThatIsThereIsUsedWhateverItsCase(): void
    {
        $this->tag(['/a.mkv'], 'Dub');

        $answer = $this->post('/tags/change', ['files' => ['/show/01.mkv', '/a.mkv'], 'add' => ['DUB', 'dub']]);

        self::assertSame([['id' => 1, 'name' => 'Dub', 'color' => 'blue', 'count' => 2]], $answer['tags']);
        self::assertSame([[1], [1]], array_column($answer['files'], 'tags'));
    }

    public function testTagsAreTakenOffAndStayInTheFileManager(): void
    {
        $this->tag(['/a.mkv', '/show/01.mkv'], 'One', 'Two');
        // Also from a file that is no longer there
        unlink($this->root . '/a.mkv');

        $answer = $this->post('/tags/change', ['files' => ['/a.mkv', '/show/01.mkv'], 'add' => [], 'remove' => [1]]);

        self::assertSame([[2], [2]], array_column($answer['files'], 'tags'));
        self::assertSame([0, 2], array_column($answer['tags'], 'count'));
    }

    public function testEachFileManagerHasItsOwnTags(): void
    {
        $this->tags->add('anime', 'Dub', FileTagColor::Red);
        $this->tags->files->add('anime', [1], ['/a.mkv']);

        self::assertSame([], $this->get('/tags'));
        self::assertSame([], self::tagsById($this->get('/files', ['id' => '/']))['/a.mkv']);
        self::assertSame(2, $this->post('/tags/change', ['files' => ['/a.mkv'], 'add' => ['Dub']])['tags'][0]['id']);
        self::assertSame('This tag does not exist any more.', $this->post('/tags/edit', ['tag' => 1, 'name' => 'Mine', 'color' => 'red'], 404)['detail']);
        self::assertSame(1, count($this->post('/tags/delete', ['tag' => 1])));
        self::assertSame(['Dub', 'Dub'], array_column($this->tags->tags, 'name'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int, string}>
     */
    public static function refusedChanges(): iterable
    {
        yield 'no file' => [['add' => ['One']], 400, 'Nothing to tag.'];
        yield 'a file that is not a path' => [['files' => [['/a.mkv']], 'add' => ['One']], 400, 'Nothing to tag.'];
        yield 'a tag to remove that is not an id' => [['files' => ['/a.mkv'], 'remove' => ['One']], 400, 'Nothing to tag.'];
        yield 'no name' => [['files' => ['/a.mkv'], 'add' => ['One', " \n "]], 400, 'A tag needs a name.'];
        yield 'a long name' => [['files' => ['/a.mkv'], 'add' => [str_repeat('è', FileTag::NAME_MAX_LENGTH + 1)]], 400, 'The name of a tag is too long: at most 50 characters.'];
        yield 'a file that is gone' => [['files' => ['/a.mkv', '/show/gone.mkv'], 'add' => ['One']], 409, '"gone.mkv" is no longer there.'];
    }

    /**
     * @param array<string, mixed> $values
     */
    #[DataProvider('refusedChanges')]
    public function testAChangeThatIsRefusedChangesNothing(array $values, int $status, string $detail): void
    {
        self::assertSame($detail, $this->post('/tags/change', $values, $status)['detail']);
        self::assertSame([[], []], [$this->tags->tags, $this->tags->files->rows]);
    }

    public function testAPathThatTheTableHasNoRoomFor(): void
    {
        $folder = str_repeat('/' . str_repeat('a', 240), 3);
        (new Filesystem())->mkdir($this->root . $folder);

        self::assertStringEndsWith('is too long to have tags.', $this->post('/tags/change', ['files' => [$folder], 'add' => ['One']], 409)['detail']);
        self::assertSame([], $this->tags->tags);
    }

    public function testTheListingsHaveTheTagsOfTheirFilesAndFolders(): void
    {
        $this->tag(['/show', '/a.mkv'], 'One');
        $this->tag(['/show/01.mkv', '/a.mkv'], 'Two');

        self::assertSame(['/show/' => [1], '/show 2/' => [], '/a.mkv' => [1, 2]], self::tagsById($this->get('/files', ['id' => '/'])));
        self::assertSame(['/show/extra/' => [], '/show/01.mkv' => [2]], self::tagsById($this->get('/files', ['id' => '/show/'])));
        self::assertSame(['/show/01.mkv' => [2], '/show 2/01.mkv' => []], self::tagsById($this->get('/search', ['id' => '/', 'q' => '01'])['entries']));
    }

    public function testTheFilesWithSomeTags(): void
    {
        $this->tag(['/show', '/show/01.mkv', '/show 2/01.mkv', '/a.mkv'], 'One');
        $this->tag(['/show/01.mkv', '/a.mkv'], 'Two');

        $found = $this->get('/search', ['tags' => '1']);
        self::assertSame(['/a.mkv' => [1, 2], '/show/' => [1], '/show/01.mkv' => [1, 2], '/show 2/01.mkv' => [1]], self::tagsById($found['entries']));
        self::assertSame([4, false, false, 0], [$found['total'], $found['truncated'], $found['incomplete'], $found['missing']]);

        // All of the tags, the name and the folder too
        self::assertSame(['/a.mkv', '/show/01.mkv'], array_column($this->get('/search', ['tags' => '2,1,1'])['entries'], 'id'));
        self::assertSame(['/show/01.mkv', '/show 2/01.mkv'], array_column($this->get('/search', ['tags' => '1', 'q' => '01'])['entries'], 'id'));
        self::assertSame(['/show/01.mkv'], array_column($this->get('/search', ['id' => '/show/', 'tags' => '1'])['entries'], 'id'));
        self::assertSame([], $this->get('/search', ['tags' => '9'])['entries']);

        // Renamed in some other way
        rename($this->root . '/a.mkv', $this->root . '/b.mkv');
        $found = $this->get('/search', ['tags' => '2']);
        self::assertSame([['/show/01.mkv'], 1, 1], [array_column($found['entries'], 'id'), $found['total'], $found['missing']]);
    }

    public function testTheTagsFollowTheFilesOfTheFileManager(): void
    {
        $this->tag(['/a.mkv'], 'One');
        $this->tag(['/show', '/show/01.mkv', '/show/extra/03.mkv', '/show 2/01.mkv'], 'Two');

        self::assertSame([1], $this->post('/rename-file', ['id' => '/a.mkv', 'name' => 'b.mkv'])['tags']);
        self::assertSame([1], $this->post('/paste', ['action' => 'move', 'files' => ['/b.mkv'], 'to' => '/show/'])['moved'][0]['file']['tags']);
        self::assertSame([2], $this->post('/rename-folder', ['id' => '/show/', 'name' => 'Show'])['tags']);
        $this->post('/delete-folder', ['id' => '/Show/extra/']);
        self::assertSame(['/Show/b.mkv', '/Show', '/Show/01.mkv', '/show 2/01.mkv'], array_column($this->tags->files->rows, 'path'));

        $this->post('/paste', ['action' => 'copy', 'files' => ['/Show/b.mkv'], 'to' => '/']);
        self::assertSame(1, self::consumeQueuedMessages('files_async'));
        self::assertSame(['/Show/' => [2], '/show 2/' => [], '/b.mkv' => [1]], self::tagsById($this->get('/files', ['id' => '/'])));

        $this->post('/delete-file', ['id' => '/Show/b.mkv']);
        self::assertSame(['/b.mkv'], array_column($this->get('/search', ['tags' => '1'])['entries'], 'id'));
    }

    public function testATagGetsAnotherNameAndColor(): void
    {
        $this->tag(['/a.mkv'], 'One', 'Two');

        self::assertSame([
            ['id' => 1, 'name' => 'Later', 'color' => 'volcano', 'count' => 1],
            ['id' => 2, 'name' => 'Two', 'color' => 'green', 'count' => 1],
        ], $this->post('/tags/edit', ['tag' => 1, 'name' => ' Later ', 'color' => 'volcano']));
        self::assertSame('LATER', $this->post('/tags/edit', ['tag' => 1, 'name' => 'LATER', 'color' => 'volcano'])[0]['name']);

        self::assertSame('There is already a tag called "two".', $this->post('/tags/edit', ['tag' => 1, 'name' => 'two', 'color' => 'red'], 409)['detail']);
        self::assertSame('This is not a color of the tags.', $this->post('/tags/edit', ['tag' => 1, 'name' => 'One', 'color' => '#fff'], 400)['detail']);
        self::assertSame('A tag needs a name.', $this->post('/tags/edit', ['tag' => 1, 'name' => '', 'color' => 'red'], 400)['detail']);
        self::assertSame(['LATER', FileTagColor::Volcano], [$this->tags->tags[1]['name'], $this->tags->tags[1]['color']]);
    }

    public function testADeletedTagIsTakenOffItsFiles(): void
    {
        $this->tag(['/a.mkv', '/show'], 'One', 'Two');

        self::assertSame(['Two'], array_column($this->post('/tags/delete', ['tag' => 1]), 'name'));
        self::assertSame(['/show/' => [2], '/show 2/' => [], '/a.mkv' => [2]], self::tagsById($this->get('/files', ['id' => '/'])));
        self::assertFileExists($this->root . '/a.mkv');
    }

    public function testANewTagHasTheColorWithTheFewestTags(): void
    {
        $names = array_map(static fn (int $number): string => "Tag $number", range(1, count(FileTagColor::cases()) + 1));
        $this->tag(['/a.mkv'], ...$names);

        self::assertSame([...FileTagColor::cases(), FileTagColor::Blue], array_column($this->tags->tags, 'color'));
    }
}
