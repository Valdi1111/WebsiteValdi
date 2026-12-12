<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Controller\ApiBookEditorFilesController;
use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorFilesNotWellFormedException;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Model\Api\EditorAddFilesInput;
use App\BooksBundle\Model\Api\EditorCoverInput;
use App\BooksBundle\Model\Api\EditorNewXhtmlInput;
use App\BooksBundle\Model\Api\EditorPathsInput;
use App\BooksBundle\Model\Api\EditorRenameInput;
use App\BooksBundle\Model\Api\EditorSpineInput;
use App\BooksBundle\Service\Editor\BookFileOperations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validation;

/**
 * The file operation routes (README §6.10) on top of BookFileOperations (replaced here; BookFileOperationsTest
 * covers it): their paths and methods, what each passes on and answers, the upload (files and paths matched, a file
 * that did not arrive), a rename refused with the files not well-formed, a book of another library or without a
 * session "not found", and the validation of the bodies.
 *
 * The actions are called directly, like the other controller tests: a WebTestCase would need a database.
 */
class ApiBookEditorFilesControllerTest extends TestCase
{
    private Library $library;
    private Book $book;
    private string $dir;

    /** @var list<array<mixed>> */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->library = (new Library())->setName('Test')->setBasePath('/tmp');
        (new \ReflectionProperty(Library::class, 'id'))->setValue($this->library, 3);
        $this->book = (new Book())->setUrl('/Book.epub')->setLibrary($this->library);
        (new \ReflectionProperty(Book::class, 'id'))->setValue($this->book, 5);
        $this->dir = sys_get_temp_dir() . '/books-editor-upload-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    public function testTheRoutes(): void
    {
        $class = new \ReflectionClass(ApiBookEditorFilesController::class);
        $prefix = $class->getAttributes(Route::class)[0]->newInstance();
        $this->assertSame('/api/libraries/{library}/books/{book}/editor', $prefix->path);
        $this->assertSame('api_libraries_id_books_id_editor_files_', $prefix->name);

        $routes = [];
        foreach (['add', 'addXhtml', 'deletePreview', 'delete', 'renamePreview', 'rename', 'spine', 'cover'] as $method) {
            $route = $class->getMethod($method)->getAttributes(Route::class)[0]->newInstance();
            $routes[$method] = [$route->methods[0], $route->path, $route->name];
        }
        $this->assertSame([
            'add' => ['POST', '/add', 'add'],
            'addXhtml' => ['POST', '/add/xhtml', 'add_xhtml'],
            'deletePreview' => ['POST', '/delete/preview', 'delete_preview'],
            'delete' => ['POST', '/delete', 'delete'],
            'renamePreview' => ['POST', '/rename/preview', 'rename_preview'],
            'rename' => ['POST', '/rename', 'rename'],
            'spine' => ['PUT', '/spine', 'spine'],
            'cover' => ['PUT', '/cover', 'cover'],
        ], $routes);
    }

    public function testAnUploadGivesEachFileItsPath(): void
    {
        $change = ['result' => ['added' => ['OEBPS/Images/a.png', 'OEBPS/Text/b.xhtml']], 'changed' => [], 'added' => ['OEBPS/Images/a.png', 'OEBPS/Text/b.xhtml'], 'renamed' => [], 'deleted' => [], 'state' => ['dirty' => true]];

        $response = $this->controller(answer: $change)->add(
            $this->book,
            new EditorAddFilesInput(['OEBPS/Images/a.png', 'OEBPS/Text/b.xhtml'], 'OEBPS/Text/c.xhtml'),
            $this->upload('a.png', 'png bytes'),
            $this->upload('b.xhtml', '<html/>'),
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($change, json_decode($response->getContent(), true));
        $this->assertSame([['add', [['name' => 'OEBPS/Images/a.png', 'content' => 'png bytes'], ['name' => 'OEBPS/Text/b.xhtml', 'content' => '<html/>']], 'OEBPS/Text/c.xhtml']], $this->calls);
    }

    public function testFilesThatDidNotArriveAreTold(): void
    {
        $response = $this->controller()->add($this->book, new EditorAddFilesInput(['OEBPS/a.png', 'OEBPS/b.png']), $this->upload('a.png', 'png'));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('2 file(s) were sent, 1 arrived', json_decode($response->getContent(), true)['detail']);

        $failed = new UploadedFile($this->dir . '/none', 'big.png', null, UPLOAD_ERR_INI_SIZE, true);
        $response = $this->controller()->add($this->book, new EditorAddFilesInput(['OEBPS/big.png']), $failed);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('"big.png" did not arrive', json_decode($response->getContent(), true)['detail']);
        $this->assertSame([], $this->calls);
    }

    public function testTheOtherOperationsPassTheirBodyOn(): void
    {
        $answer = ['result' => [], 'changed' => [], 'added' => [], 'renamed' => [], 'deleted' => [], 'state' => []];
        $controller = $this->controller(answer: $answer);

        $controller->addXhtml($this->book, new EditorNewXhtmlInput('OEBPS/Text/new.xhtml', 'OEBPS/Text/a.xhtml'));
        $controller->deletePreview($this->book, new EditorPathsInput(['OEBPS/a.css']));
        $controller->delete($this->book, new EditorPathsInput(['OEBPS/a.css', 'OEBPS/b.css']));
        $controller->renamePreview($this->book, new EditorRenameInput([['from' => 'OEBPS/a.css', 'to' => 'OEBPS/b.css']]));
        $controller->rename($this->book, new EditorRenameInput([['from' => 'OEBPS/a.css', 'to' => 'OEBPS/b.css']]));
        $controller->spine($this->book, new EditorSpineInput([['path' => 'OEBPS/a.xhtml', 'linear' => false]]));
        $response = $controller->cover($this->book, new EditorCoverInput('OEBPS/a.png'));

        $this->assertSame($answer, json_decode($response->getContent(), true));
        $this->assertSame([
            ['xhtml', 'OEBPS/Text/new.xhtml', 'OEBPS/Text/a.xhtml'],
            ['deletePreview', ['OEBPS/a.css']],
            ['delete', ['OEBPS/a.css', 'OEBPS/b.css']],
            ['renamePreview', [['from' => 'OEBPS/a.css', 'to' => 'OEBPS/b.css']]],
            ['rename', [['from' => 'OEBPS/a.css', 'to' => 'OEBPS/b.css']]],
            ['spine', [['path' => 'OEBPS/a.xhtml', 'linear' => false]]],
            ['cover', 'OEBPS/a.png'],
        ], $this->calls);
    }

    public function testARenameRefusedForFilesNotWellFormedListsThem(): void
    {
        $files = [['path' => 'OEBPS/Text/a.xhtml', 'line' => 3, 'message' => 'Opening and ending tag mismatch']];

        $response = $this->controller(throw: new EditorFilesNotWellFormedException($files))->rename($this->book, new EditorRenameInput([['from' => 'OEBPS/b.css', 'to' => 'OEBPS/c.css']]));

        $this->assertSame(422, $response->getStatusCode());
        $body = json_decode($response->getContent(), true);
        $this->assertSame($files, $body['not_well_formed']);
        $this->assertStringContainsString('not well-formed', $body['detail']);
    }

    public function testRefusalsAndUnknownBooks(): void
    {
        $other = (new Library())->setName('Other')->setBasePath('/tmp');
        (new \ReflectionProperty(Library::class, 'id'))->setValue($other, 4);
        $book = (new Book())->setUrl('/Book.epub')->setLibrary($other);

        $this->assertStatus(404, fn () => $this->controller()->delete($book, new EditorPathsInput(['OEBPS/a.css'])));
        $this->assertSame([], $this->calls);
        $this->assertStatus(404, fn () => $this->controller(throw: new EditorNotFoundException('The book is not open in the editor.'))->cover($this->book, new EditorCoverInput('a.png')));
        $response = $this->controller(throw: new EditorException('"mimetype" is a file of the container itself: it cannot be deleted.'))->delete($this->book, new EditorPathsInput(['mimetype']));
        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('cannot be deleted', json_decode($response->getContent(), true)['detail']);
    }

    public function testTheBodiesAreValidated(): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $valid = static fn (object $input): bool => count($validator->validate($input)) === 0;

        $this->assertTrue($valid(new EditorAddFilesInput(['OEBPS/a.png'])));
        $this->assertFalse($valid(new EditorAddFilesInput([])));
        $this->assertFalse($valid(new EditorAddFilesInput(array_fill(0, BookFileOperations::MAX_UPLOAD_FILES + 1, 'OEBPS/a.png'))));
        $this->assertFalse($valid(new EditorAddFilesInput([''])));

        $this->assertTrue($valid(new EditorNewXhtmlInput('OEBPS/Text/a.xhtml')));
        $this->assertFalse($valid(new EditorNewXhtmlInput('')));

        $this->assertTrue($valid(new EditorPathsInput(['OEBPS/a.css'])));
        $this->assertFalse($valid(new EditorPathsInput([])));

        $this->assertTrue($valid(new EditorRenameInput([['from' => 'OEBPS/a.css', 'to' => 'OEBPS/b.css']])));
        $this->assertFalse($valid(new EditorRenameInput([])));
        $this->assertFalse($valid(new EditorRenameInput([['from' => 'OEBPS/a.css']])));
        $this->assertFalse($valid(new EditorRenameInput([['from' => 'OEBPS/a.css', 'to' => '']])));

        $this->assertTrue($valid(new EditorSpineInput([['path' => 'OEBPS/a.xhtml', 'linear' => true]])));
        $this->assertFalse($valid(new EditorSpineInput([])));
        $this->assertFalse($valid(new EditorSpineInput([['path' => 'OEBPS/a.xhtml', 'linear' => 'no']])));
        $this->assertFalse($valid(new EditorSpineInput([['path' => 'OEBPS/a.xhtml']])));

        $this->assertTrue($valid(new EditorCoverInput('OEBPS/a.png')));
        $this->assertFalse($valid(new EditorCoverInput('')));
    }

    private function upload(string $name, string $content): UploadedFile
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function controller(array $answer = [], ?\Throwable $throw = null): ApiBookEditorFilesController
    {
        $service = $this->createStub(BookFileOperations::class);
        $record = function (array $call) use ($answer, $throw): array {
            $this->calls[] = $call;
            if ($throw !== null) {
                throw $throw;
            }

            return $answer;
        };
        $service->method('add')->willReturnCallback(fn (Book $book, array $files, ?string $after = null): array => $record(['add', $files, $after]));
        $service->method('newXhtml')->willReturnCallback(fn (Book $book, string $path, ?string $after = null): array => $record(['xhtml', $path, $after]));
        $service->method('deletePreview')->willReturnCallback(fn (Book $book, array $paths): array => $record(['deletePreview', $paths]));
        $service->method('delete')->willReturnCallback(fn (Book $book, array $paths): array => $record(['delete', $paths]));
        $service->method('renamePreview')->willReturnCallback(fn (Book $book, array $renames): array => $record(['renamePreview', $renames]));
        $service->method('rename')->willReturnCallback(fn (Book $book, array $renames): array => $record(['rename', $renames]));
        $service->method('setSpine')->willReturnCallback(fn (Book $book, array $spine): array => $record(['spine', $spine]));
        $service->method('setCover')->willReturnCallback(fn (Book $book, string $path): array => $record(['cover', $path]));

        $controller = new ApiBookEditorFilesController($service);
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
