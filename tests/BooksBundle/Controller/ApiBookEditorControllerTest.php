<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Controller\ApiBookEditorController;
use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\BookFileNotFoundException;
use App\BooksBundle\Exception\EditorConflictException;
use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Exception\LibraryUnavailableException;
use App\BooksBundle\Model\Api\EditorFileInput;
use App\BooksBundle\Model\Api\EditorSaveInput;
use App\BooksBundle\Service\Editor\BookEditor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The editor routes on top of BookEditor (replaced here, BookEditorTest covers it; the real one for a 422 that must
 * not show the server's folders): a book of another library is "not found", the editor's exceptions become
 * 400/404/409/422/503 (409 with its reason), a write needs If-Match, and the files are served with their media type,
 * the CSP, nosniff, no-cache and their ETag (304 while unchanged).
 *
 * The actions are called directly, like the other controller tests: a WebTestCase would need a database.
 */
class ApiBookEditorControllerTest extends TestCase
{
    private Library $library;
    private Book $book;

    /** @var list<array<mixed>> */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->library = (new Library())->setName('Test')->setBasePath('/tmp');
        (new \ReflectionProperty(Library::class, 'id'))->setValue($this->library, 3);
        $this->book = (new Book())->setUrl('/Book.epub')->setLibrary($this->library);
        (new \ReflectionProperty(Book::class, 'id'))->setValue($this->book, 5);
    }

    public function testABookOfAnotherLibraryIsNotFound(): void
    {
        $other = (new Library())->setName('Other')->setBasePath('/tmp');
        (new \ReflectionProperty(Library::class, 'id'))->setValue($other, 4);
        $book = (new Book())->setUrl('/Book.epub')->setLibrary($other);

        $this->assertStatus(404, fn () => $this->controller()->state($book));
        $this->assertSame([], $this->calls);
    }

    public function testOpenAndStateAnswerTheStateOfTheEditor(): void
    {
        $response = $this->controller(state: ['book_id' => 5, 'dirty' => false])->open(null, $this->book);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['book_id' => 5, 'dirty' => false], json_decode($response->getContent(), true));
        $this->assertSame(['book_id' => 5, 'dirty' => false], json_decode($this->controller(state: ['book_id' => 5, 'dirty' => false])->state($this->book)->getContent(), true));
    }

    public function testAConflictIsA409WithItsReason(): void
    {
        $controller = $this->controller(throw: new EditorConflictException(EditorConflictException::REASON_SOURCE, 'Changed on disk.'));

        $response = $controller->save($this->book, new EditorSaveInput(overwrite: false));

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(['title' => 'Conflict', 'status' => 409, 'detail' => 'Changed on disk.', 'reason' => 'source_changed'], json_decode($response->getContent(), true));
        $this->assertSame([['save', false]], $this->calls);
    }

    /**
     * @return iterable<string, array{\Throwable, int, string, string}>
     */
    public static function exceptions(): iterable
    {
        yield 'no session' => [new EditorNotFoundException('The book is not open in the editor.'), 404, 'Not Found', 'The book is not open in the editor.'];
        yield 'refused' => [new EditorException('The book is protected by DRM.'), 422, 'Unprocessable Content', 'The book is protected by DRM.'];
        yield 'not a zip' => [new EpubReadException('Not a zip.'), 422, 'Unprocessable Content', 'Not a zip.'];
        yield 'unsafe path' => [new InvalidBookPathException('Invalid book path.'), 400, 'Bad Request', 'Invalid book path.'];
        yield 'no file' => [new BookFileNotFoundException('File "/a/b.epub" not found in library "Test".'), 404, 'Not Found', 'The file of the book is no longer in the library: it was moved, renamed or deleted.'];
        yield 'no library folder' => [new LibraryUnavailableException('The folder of library "Test" does not exist.'), 503, 'Service Unavailable', 'The folder of the library cannot be reached: its disk may not be mounted.'];
    }

    /**
     * Answered as JSON with the message: thrown as HTTP exceptions, the message would be replaced by the status
     * text without debug (production).
     */
    #[DataProvider('exceptions')]
    public function testTheEditorsExceptionsBecomeHttpAnswersWithTheirMessage(\Throwable $exception, int $status, string $title, string $detail): void
    {
        $response = $this->controller(throw: $exception)->open(null, $this->book);

        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame(['title' => $title, 'status' => $status, 'detail' => $detail], json_decode($response->getContent(), true));
    }

    /**
     * EpubArchive names the book's file by its absolute path (for the logs of the library scan and the reader): the
     * answer names it by its file name, without the folders of the server.
     */
    public function testA422DoesNotShowTheFoldersOfTheServer(): void
    {
        $exception = new EpubReadException('EPUB file "/tmp/Book.epub" is not a readable zip archive (code 19).');

        $response = $this->controller(throw: $exception)->open(null, $this->book);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('EPUB file "Book.epub" is not a readable zip archive (code 19).', json_decode($response->getContent(), true)['detail']);
    }

    public function testSaveWithoutBodyDoesNotOverwrite(): void
    {
        $this->controller(state: ['state' => [], 'warnings' => []])->save($this->book);

        $this->assertSame([['save', false]], $this->calls);
    }

    public function testAWriteNeedsIfMatch(): void
    {
        $this->assertStatus(428, fn () => $this->controller()->filePut(new Request(), $this->book, 'a.css', new EditorFileInput('x')));
        $this->assertSame([], $this->calls);
    }

    public function testAWriteGivesTheEtagToTheEditorAndAnswersTheNewOne(): void
    {
        $request = new Request();
        $request->headers->set('If-Match', 'W/"abc123"');

        $response = $this->controller(etag: 'def456')->filePut($request, $this->book, 'OEBPS/a.css', new EditorFileInput('p {}'));

        $this->assertSame([['write', 'OEBPS/a.css', 'p {}', 'abc123']], $this->calls);
        $this->assertSame(['etag' => 'def456'], json_decode($response->getContent(), true));
        $this->assertSame('"def456"', $response->headers->get('ETag'));
    }

    public function testAFileIsServedWithItsTypeTheCspAndItsEtag(): void
    {
        $response = $this->controller()->fileGet(new Request(), $this->book, 'OEBPS/Text/a.xhtml');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('<html/>', $response->getContent());
        $this->assertSame('application/xhtml+xml', $response->headers->get('Content-Type'));
        $this->assertSame(ApiBookEditorController::CONTENT_SECURITY_POLICY, $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString("script-src 'none'", $response->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('"' . sha1('<html/>') . '"', $response->headers->get('ETag'));
        $this->assertStringContainsString('no-cache', $response->headers->get('Cache-Control'));
        $this->assertSame([['read', 'OEBPS/Text/a.xhtml']], $this->calls);
    }

    public function testThePreviewAsksForDeobfuscatedFontsWithTheSameHeaders(): void
    {
        $response = $this->controller()->preview(new Request(), $this->book, 'OEBPS/Text/a.xhtml');

        $this->assertSame([['preview', 'OEBPS/Text/a.xhtml']], $this->calls);
        $this->assertSame('application/xhtml+xml', $response->headers->get('Content-Type'));
        $this->assertSame(ApiBookEditorController::CONTENT_SECURITY_POLICY, $response->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function testAnUnchangedFileIsA304(): void
    {
        $request = new Request();
        $request->headers->set('If-None-Match', '"' . sha1('<html/>') . '"');

        $response = $this->controller()->fileGet($request, $this->book, 'OEBPS/Text/a.xhtml');

        $this->assertSame(304, $response->getStatusCode());
        $this->assertSame('', $response->getContent());
    }

    public function testDiscardAndClose(): void
    {
        $this->assertSame(['id' => 5], json_decode($this->controller()->discard($this->book)->getContent(), true));
        $this->assertSame(['closed' => true], json_decode($this->controller()->close($this->book)->getContent(), true));
        $this->assertSame([['discard'], ['close']], $this->calls);
    }

    public function testEtagsAreReadWithoutQuotesOrWeakMarker(): void
    {
        $this->assertSame('abc', ApiBookEditorController::parseEtag('"abc"'));
        $this->assertSame('abc', ApiBookEditorController::parseEtag('W/"abc"'));
        $this->assertSame('abc', ApiBookEditorController::parseEtag('abc'));
        $this->assertNull(ApiBookEditorController::parseEtag(null));
        $this->assertNull(ApiBookEditorController::parseEtag(''));
        $this->assertNull(ApiBookEditorController::parseEtag('*'));
        $this->assertNull(ApiBookEditorController::parseEtag('""'));
        $sha1 = sha1('x');
        // As Caddy's "encode" changes them for a compressed body
        $this->assertSame($sha1, ApiBookEditorController::parseEtag('"' . $sha1 . '-zstd"'));
        $this->assertSame($sha1, ApiBookEditorController::parseEtag('W/"' . $sha1 . '-gzip"'));
        $this->assertSame('not-a-sha1-zstd', ApiBookEditorController::parseEtag('"not-a-sha1-zstd"'));
    }

    public function testAnUnchangedFileIsA304EvenWithTheEtagOfACompressingProxy(): void
    {
        $request = new Request();
        $request->headers->set('If-None-Match', '"' . sha1('<html/>') . '-zstd"');

        $this->assertSame(304, $this->controller()->fileGet($request, $this->book, 'OEBPS/Text/a.xhtml')->getStatusCode());
    }

    private function controller(array $state = [], ?\Throwable $throw = null, string $etag = 'etag'): ApiBookEditorController
    {
        $editor = $this->createStub(BookEditor::class);
        $result = function (mixed $value) use ($throw): mixed {
            if ($throw !== null) {
                throw $throw;
            }

            return $value;
        };
        $editor->method('open')->willReturnCallback(function () use ($result, $state): array {
            $this->calls[] = ['open'];

            return $result($state);
        });
        $editor->method('getState')->willReturnCallback(function () use ($result, $state): array {
            $this->calls[] = ['state'];

            return $result($state);
        });
        $editor->method('save')->willReturnCallback(function (Book $book, bool $overwrite) use ($result, $state): array {
            $this->calls[] = ['save', $overwrite];

            return $result($state);
        });
        $editor->method('readFile')->willReturnCallback(function (Book $book, string $path, bool $deobfuscate = false) use ($result): array {
            $this->calls[] = [$deobfuscate ? 'preview' : 'read', $path];

            return $result(['path' => $path, 'content' => '<html/>', 'media_type' => 'application/xhtml+xml', 'etag' => sha1('<html/>'), 'obfuscation' => null]);
        });
        $editor->method('writeFile')->willReturnCallback(function (Book $book, string $path, string $content, string $ifMatch) use ($result, $etag): string {
            $this->calls[] = ['write', $path, $content, $ifMatch];

            return $result($etag);
        });
        $editor->method('discard')->willReturnCallback(function () use ($result): void {
            $this->calls[] = ['discard'];
            $result(null);
        });
        $editor->method('close')->willReturnCallback(function () use ($result): bool {
            $this->calls[] = ['close'];

            return $result(true);
        });

        $controller = new ApiBookEditorController($editor);
        $controller->setLibrary($this->library);
        $controller->setContainer(new Container());

        return $controller;
    }

    private function assertStatus(int $status, callable $action): void
    {
        try {
            $response = $action();
            $this->assertSame($status, $response->getStatusCode());
        } catch (HttpExceptionInterface $e) {
            $this->assertSame($status, $e->getStatusCode(), $e->getMessage());
        }
    }
}
