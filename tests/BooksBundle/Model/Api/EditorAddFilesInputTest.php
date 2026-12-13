<?php

namespace App\Tests\BooksBundle\Model\Api;

use App\BooksBundle\Controller\ApiBookEditorFilesController;
use App\BooksBundle\Model\Api\EditorAddFilesInput;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestPayloadValueResolver;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadataFactory;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The upload of the editor's "Add files" (POST …/editor/add, README §6.10) bound as the kernel binds it: a multipart
 * body whose "paths[]" and "after" fill EditorAddFilesInput (#[MapRequestPayload]) and whose "files[]" become the
 * variadic UploadedFile arguments (#[MapUploadedFile]), in the same order.
 */
class EditorAddFilesInputTest extends KernelTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/books-editor-binding-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    public function testAMultipartBodyIsBoundToThePathsAndTheFiles(): void
    {
        $arguments = $this->bind(['paths' => ['OEBPS/Images/a.png', 'OEBPS/Text/b.xhtml'], 'after' => 'OEBPS/Text/c.xhtml'], [$this->upload('a.png'), $this->upload('b.xhtml')]);

        $this->assertCount(3, $arguments);
        $this->assertEquals(new EditorAddFilesInput(['OEBPS/Images/a.png', 'OEBPS/Text/b.xhtml'], 'OEBPS/Text/c.xhtml'), $arguments[0]);
        $this->assertSame(['a.png', 'b.xhtml'], [$arguments[1]->getClientOriginalName(), $arguments[2]->getClientOriginalName()]);
    }

    public function testWithoutAfterTheNewPagesGoAtTheEnd(): void
    {
        $arguments = $this->bind(['paths' => ['OEBPS/Images/a.png']], [$this->upload('a.png')]);

        $this->assertNull($arguments[0]->after);
        $this->assertCount(2, $arguments);
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<UploadedFile>   $files
     *
     * @return list<mixed> the arguments after "book": the input, then the files
     */
    private function bind(array $fields, array $files): array
    {
        self::bootKernel();
        $resolver = static::getContainer()->get('argument_resolver.request_payload');
        $this->assertInstanceOf(RequestPayloadValueResolver::class, $resolver);

        $request = Request::create('/api/libraries/3/books/5/editor/add', 'POST', $fields, [], ['files' => $files], ['CONTENT_TYPE' => 'multipart/form-data; boundary=x']);
        $metadata = (new ArgumentMetadataFactory())->createArgumentMetadata(
            [ApiBookEditorFilesController::class, 'add'],
            new \ReflectionMethod(ApiBookEditorFilesController::class, 'add'),
        );
        $resolved = [];
        foreach (array_slice($metadata, 1) as $argument) {
            array_push($resolved, ...$resolver->resolve($request, $argument));
        }
        $this->assertCount(2, $resolved);

        $event = new ControllerArgumentsEvent(self::$kernel, static fn (): null => null, $resolved, $request, HttpKernelInterface::MAIN_REQUEST);
        $resolver->onKernelControllerArguments($event);

        return $event->getArguments();
    }

    private function upload(string $name): UploadedFile
    {
        file_put_contents($this->dir . '/' . $name, 'content of ' . $name);

        return new UploadedFile($this->dir . '/' . $name, $name, null, null, true);
    }
}
