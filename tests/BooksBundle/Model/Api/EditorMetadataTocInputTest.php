<?php

namespace App\Tests\BooksBundle\Model\Api;

use App\BooksBundle\Controller\ApiBookEditorMetadataController;
use App\BooksBundle\Controller\ApiBookEditorTocController;
use App\BooksBundle\Model\Api\EditorMetadataInput;
use App\BooksBundle\Model\Api\EditorTocInput;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestPayloadValueResolver;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadataFactory;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The bodies of PUT …/editor/metadata and PUT …/editor/toc as the actions get them: bound by the application's
 * RequestPayloadValueResolver with the #[MapRequestPayload] of the action (snake_case properties, the lists kept as
 * arrays with their snake_case keys), and refused with 422 when their shape is wrong.
 */
class EditorMetadataTocInputTest extends KernelTestCase
{
    public function testTheMetadataAreBound(): void
    {
        $input = $this->bind(ApiBookEditorMetadataController::class, EditorMetadataInput::class, [
            'etag' => 'abc',
            'title' => 'T',
            'creators' => [['index' => 0, 'name' => 'A', 'role' => 'aut', 'file_as' => 'A, B'], ['index' => null, 'name' => 'C', 'role' => null, 'file_as' => null]],
            'contributors' => [],
            'languages' => [['index' => 0, 'value' => 'en_US']],
            'publisher' => null,
            'date' => '2020-01-01 10:00',
            'description' => "Line\nline",
            'subjects' => [['value' => 'New']],
            'identifiers' => [['index' => 0, 'value' => 'x', 'scheme' => 'uuid']],
            'rights' => null,
            'series' => 'S',
            'series_index' => '1.0',
        ]);

        $this->assertInstanceOf(EditorMetadataInput::class, $input);
        $this->assertSame('1.0', $input->seriesIndex);
        $this->assertSame('A, B', $input->creators[0]['file_as']);
        $this->assertSame([['value' => 'New']], $input->subjects);
        // Formats are the service's: the book's own values go through
        $this->assertSame('en_US', $input->languages[0]['value']);
        $this->assertSame('2020-01-01 10:00', $input->date);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function refusedMetadata(): iterable
    {
        $valid = ['etag' => 'abc', 'title' => 'T', 'languages' => [['value' => 'en']], 'identifiers' => [['value' => 'x']]];
        yield 'no title' => [['title' => ''] + $valid];
        yield 'no language' => [['languages' => []] + $valid];
        yield 'no identifier' => [['identifiers' => []] + $valid];
        yield 'a creator without a name' => [['creators' => [['name' => '']]] + $valid];
        // White space alone, trimmed as the editor page trims it: an empty element would be written
        foreach (["white space" => ' ', 'an ideographic space' => "\u{3000}", 'no-break spaces' => "\u{00A0}\u{FEFF}"] as $label => $blank) {
            yield "a creator whose name is {$label}" => [['creators' => [['name' => $blank]]] + $valid];
            yield "a contributor whose name is {$label}" => [['contributors' => [['name' => $blank]]] + $valid];
            yield "a language that is {$label}" => [['languages' => [['value' => $blank]]] + $valid];
            yield "a subject that is {$label}" => [['subjects' => [['value' => $blank]]] + $valid];
            yield "an identifier that is {$label}" => [['identifiers' => [['value' => $blank]]] + $valid];
        }
        yield 'a key in camelCase' => [['creators' => [['name' => 'A', 'fileAs' => 'B']]] + $valid];
        yield 'an index that is not a number' => [['subjects' => [['index' => 'one', 'value' => 'x']]] + $valid];
        yield 'no etag' => [['etag' => null] + $valid];
    }

    #[DataProvider('refusedMetadata')]
    public function testWrongMetadataAreA422(array $body): void
    {
        $this->assertRefused(ApiBookEditorMetadataController::class, EditorMetadataInput::class, $body);
    }

    public function testATableOfContentsIsBound(): void
    {
        $input = $this->bind(ApiBookEditorTocController::class, EditorTocInput::class, [
            'etag' => 'abc',
            'entries' => [
                ['title' => 'One', 'path' => 'OEBPS/a.xhtml', 'fragment' => null, 'depth' => 1, 'heading_index' => 0, 'heading_text' => 'One'],
                ['title' => 'Two', 'path' => 'OEBPS/b.xhtml', 'depth' => 2],
            ],
        ]);

        $this->assertInstanceOf(EditorTocInput::class, $input);
        $this->assertSame(0, $input->entries[0]['heading_index']);
        $this->assertSame(2, $input->entries[1]['depth']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function refusedTocs(): iterable
    {
        yield 'no entry' => [['etag' => 'abc', 'entries' => []]];
        yield 'no target' => [['etag' => 'abc', 'entries' => [['title' => 'One', 'path' => '', 'depth' => 1]]]];
        yield 'a depth of 0' => [['etag' => 'abc', 'entries' => [['title' => 'One', 'path' => 'a.xhtml', 'depth' => 0]]]];
        yield 'a depth as text' => [['etag' => 'abc', 'entries' => [['title' => 'One', 'path' => 'a.xhtml', 'depth' => '1']]]];
        yield 'an unknown key' => [['etag' => 'abc', 'entries' => [['title' => 'One', 'path' => 'a.xhtml', 'depth' => 1, 'key' => 'x']]]];
    }

    #[DataProvider('refusedTocs')]
    public function testAWrongTableOfContentsIsA422(array $body): void
    {
        $this->assertRefused(ApiBookEditorTocController::class, EditorTocInput::class, $body);
    }

    private function assertRefused(string $controller, string $type, array $body): void
    {
        try {
            $this->bind($controller, $type, $body);
            $this->fail('The body was accepted.');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $e->getStatusCode(), $e->getMessage());
        }
    }

    /**
     * Binds a JSON body as the kernel does for the PUT action of the controller: the resolver gives the attribute,
     * then maps and validates it when the controller arguments are known.
     */
    private function bind(string $controller, string $type, array $body): object
    {
        self::bootKernel();
        $resolver = static::getContainer()->get('argument_resolver.request_payload');
        $this->assertInstanceOf(RequestPayloadValueResolver::class, $resolver);

        $request = Request::create('/api/libraries/3/books/5/editor/x', 'PUT', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($body, JSON_THROW_ON_ERROR));
        $resolved = [...$resolver->resolve($request, $this->argument($controller, $type))];
        $this->assertCount(1, $resolved);
        $this->assertInstanceOf(MapRequestPayload::class, $resolved[0]);

        $event = new ControllerArgumentsEvent(self::$kernel, static fn (): null => null, $resolved, $request, HttpKernelInterface::MAIN_REQUEST);
        $resolver->onKernelControllerArguments($event);

        return $event->getArguments()[0];
    }

    private function argument(string $controller, string $type): ArgumentMetadata
    {
        foreach ((new ArgumentMetadataFactory())->createArgumentMetadata([$controller, 'write'], new \ReflectionMethod($controller, 'write')) as $argument) {
            if ($argument->getType() === $type) {
                return $argument;
            }
        }
        $this->fail(sprintf('%s::write() has no %s argument.', $controller, $type));
    }
}
