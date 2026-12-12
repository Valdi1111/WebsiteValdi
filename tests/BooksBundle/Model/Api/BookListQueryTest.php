<?php

namespace App\Tests\BooksBundle\Model\Api;

use App\BooksBundle\Controller\ApiBooksController;
use App\BooksBundle\Model\Api\BookListQuery;
use App\BooksBundle\Model\BookListSort;
use App\BooksBundle\Model\BookReadStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestPayloadValueResolver;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadataFactory;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Validator\Validation;

/**
 * The query string of GET /api/libraries/{library}/books/all (BookListQuery):
 * - its constraints, with the real validator: the page size, the offset, the order, the shelf ("none" or an id) and
 *   the length of the search;
 * - the words of the search, the direction of each sort and whether the list is filtered;
 * - the binding the action really gets: the #[MapQueryString] argument of ApiBooksController::apiBooksAll() read by
 *   reflection, resolved by the application's RequestPayloadValueResolver (strings of the query string to ints and
 *   enums, the defaults for an empty query string, 400 and not the default 404 for a value it refuses).
 */
class BookListQueryTest extends KernelTestCase
{
    /**
     * @param array<string, mixed> $values
     * @return list<string> property path of each violation
     */
    private function violations(array $values): array
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $paths = [];
        foreach ($validator->validate(new BookListQuery(...$values)) as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        return $paths;
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function inputs(): iterable
    {
        yield 'defaults' => [[], []];
        yield 'limit 0' => [['limit' => 0], ['limit']];
        yield 'limit 1' => [['limit' => 1], []];
        yield 'limit 100' => [['limit' => 100], []];
        yield 'limit 101' => [['limit' => 101], ['limit']];
        yield 'offset 0' => [['offset' => 0], []];
        yield 'negative offset' => [['offset' => -1], ['offset']];
        yield 'order asc' => [['order' => 'asc'], []];
        yield 'order desc' => [['order' => 'desc'], []];
        yield 'order in capitals' => [['order' => 'DESC'], ['order']];
        yield 'another order' => [['order' => 'up'], ['order']];
        yield 'shelf none' => [['shelf' => 'none'], []];
        yield 'shelf id' => [['shelf' => '12'], []];
        yield 'shelf id of ten digits' => [['shelf' => '1234567890'], []];
        yield 'shelf 0' => [['shelf' => '0'], ['shelf']];
        yield 'shelf with a leading zero' => [['shelf' => '012'], ['shelf']];
        yield 'shelf not a number' => [['shelf' => 'abc'], ['shelf']];
        yield 'negative shelf' => [['shelf' => '-1'], ['shelf']];
        yield 'shelf None' => [['shelf' => 'None'], ['shelf']];
        yield 'shelf of eleven digits' => [['shelf' => '12345678901'], ['shelf']];
        // ?shelf= with nothing after it: the Regex constraint lets an empty string through, NotBlank does not
        yield 'empty shelf' => [['shelf' => ''], ['shelf']];
        yield 'search of 255 characters' => [['q' => str_repeat('a', 255)], []];
        yield 'search of 256 characters' => [['q' => str_repeat('a', 256)], ['q']];
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string> $expected
     */
    #[DataProvider('inputs')]
    public function testValidation(array $values, array $expected): void
    {
        $this->assertSame($expected, $this->violations($values));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function shelvesFollowedByALineBreak(): iterable
    {
        yield 'shelf id' => ["12\n"];
        yield 'none' => ["none\n"];
    }

    /**
     * The pattern of `shelf` ends with "\z": with "$", which also matches before a final line break, "12\n" and
     * "none\n" (?shelf=none%0A) passed the validation, and "none\n", not being SHELF_NONE, was filtered as the shelf
     * id 0: an empty list instead of the books in no shelf.
     */
    #[DataProvider('shelvesFollowedByALineBreak')]
    public function testAShelfFollowedByALineBreakIsRefused(string $shelf): void
    {
        $this->assertSame(['shelf'], $this->violations(['shelf' => $shelf]));
    }

    public function testTheWordsOfTheSearch(): void
    {
        $this->assertSame([], (new BookListQuery())->terms());
        $this->assertSame([], (new BookListQuery(q: " \t\n "))->terms());
        $this->assertSame(['over', 'lord'], (new BookListQuery(q: "  over \t\n lord  "))->terms(), 'Any run of white space separates two words');
        $this->assertSame(['réincarnation', 'slime'], (new BookListQuery(q: "réincarnation\u{00A0}slime"))->terms(), 'Unicode white space too');
        $this->assertSame(
            ['1', '2', '3', '4', '5', '6', '7', '8'],
            (new BookListQuery(q: '1 2 3 4 5 6 7 8 9 10'))->terms(),
            'At most 8 words, the rest is ignored',
        );
    }

    /**
     * @return iterable<string, array{BookListSort, \SortDirection}>
     */
    public static function naturalDirections(): iterable
    {
        yield 'recent' => [BookListSort::Recent, \SortDirection::Descending];
        yield 'added' => [BookListSort::Added, \SortDirection::Descending];
        yield 'progress' => [BookListSort::Progress, \SortDirection::Descending];
        yield 'title' => [BookListSort::Title, \SortDirection::Ascending];
        yield 'author' => [BookListSort::Author, \SortDirection::Ascending];
        yield 'series' => [BookListSort::Series, \SortDirection::Ascending];
        yield 'path' => [BookListSort::Path, \SortDirection::Ascending];
    }

    #[DataProvider('naturalDirections')]
    public function testTheDirection(BookListSort $sort, \SortDirection $natural): void
    {
        $this->assertSame($natural, (new BookListQuery(sort: $sort))->direction(), 'The natural direction when the order is missing');
        $this->assertSame(\SortDirection::Ascending, (new BookListQuery(sort: $sort, order: 'asc'))->direction());
        $this->assertSame(\SortDirection::Descending, (new BookListQuery(sort: $sort, order: 'desc'))->direction());
    }

    public function testWhetherTheListIsFiltered(): void
    {
        $this->assertFalse((new BookListQuery())->isFiltered());
        $this->assertFalse((new BookListQuery(q: '   '))->isFiltered(), 'A search of white space only searches nothing');
        $this->assertFalse((new BookListQuery(limit: 5, offset: 40, sort: BookListSort::Title, order: 'desc'))->isFiltered(), 'The page and the sort do not filter');
        $this->assertTrue((new BookListQuery(q: 'lord'))->isFiltered());
        $this->assertTrue((new BookListQuery(status: BookReadStatus::Unread))->isFiltered());
        $this->assertTrue((new BookListQuery(shelf: BookListQuery::SHELF_NONE))->isFiltered());
        $this->assertTrue((new BookListQuery(shelf: '12'))->isFiltered());
    }

    /**
     * The argument as the action declares it, attribute included.
     */
    private function queryArgument(): ArgumentMetadata
    {
        $arguments = (new ArgumentMetadataFactory())->createArgumentMetadata(
            [ApiBooksController::class, 'apiBooksAll'],
            new \ReflectionMethod(ApiBooksController::class, 'apiBooksAll'),
        );
        foreach ($arguments as $argument) {
            if ($argument->getType() === BookListQuery::class) {
                return $argument;
            }
        }
        $this->fail('apiBooksAll() has no BookListQuery argument.');
    }

    /**
     * Binds the query string as the kernel does: the resolver gives the attribute for the argument, then maps and
     * validates it when the controller arguments are known.
     */
    private function bind(string $queryString): BookListQuery
    {
        self::bootKernel();
        $resolver = static::getContainer()->get('argument_resolver.request_payload');
        $this->assertInstanceOf(RequestPayloadValueResolver::class, $resolver);

        $request = Request::create('/api/libraries/3/books/all' . ($queryString === '' ? '' : '?' . $queryString));
        $resolved = [...$resolver->resolve($request, $this->queryArgument())];
        $this->assertCount(1, $resolved);
        $this->assertInstanceOf(MapQueryString::class, $resolved[0]);

        $event = new ControllerArgumentsEvent(self::$kernel, static fn (): null => null, $resolved, $request, HttpKernelInterface::MAIN_REQUEST);
        $resolver->onKernelControllerArguments($event);

        $arguments = $event->getArguments();
        $this->assertCount(1, $arguments);
        $this->assertInstanceOf(BookListQuery::class, $arguments[0]);

        return $arguments[0];
    }

    public function testTheActionMapsTheQueryStringEvenWhenEmptyAndRefusesItWith400(): void
    {
        $attribute = $this->queryArgument()->getAttributesOfType(MapQueryString::class)[0] ?? null;

        $this->assertInstanceOf(MapQueryString::class, $attribute);
        $this->assertTrue($attribute->mapWhenEmpty);
        $this->assertSame(Response::HTTP_BAD_REQUEST, $attribute->validationFailedStatusCode);
    }

    public function testAnEmptyQueryStringGivesTheDefaults(): void
    {
        $query = $this->bind('');

        $this->assertEquals(new BookListQuery(), $query);
        $this->assertSame(20, $query->limit);
        $this->assertSame(0, $query->offset);
        $this->assertSame(BookListSort::Recent, $query->sort);
        $this->assertNull($query->order);
        $this->assertNull($query->status);
        $this->assertNull($query->shelf);
        $this->assertNull($query->q);
    }

    public function testTheQueryStringIsBound(): void
    {
        $query = $this->bind('limit=10&offset=20&sort=title&order=desc&status=read&shelf=none&q=over+lord');

        $this->assertSame(10, $query->limit);
        $this->assertSame(20, $query->offset);
        $this->assertSame(BookListSort::Title, $query->sort);
        $this->assertSame('desc', $query->order);
        $this->assertSame(\SortDirection::Descending, $query->direction());
        $this->assertSame(BookReadStatus::Read, $query->status);
        $this->assertSame(BookListQuery::SHELF_NONE, $query->shelf);
        $this->assertSame('over lord', $query->q);
        $this->assertSame(['over', 'lord'], $query->terms());
    }

    public function testAShelfIdStaysAString(): void
    {
        $query = $this->bind('shelf=12&sort=progress');

        $this->assertSame('12', $query->shelf);
        $this->assertSame(BookListSort::Progress, $query->sort);
        $this->assertSame(\SortDirection::Descending, $query->direction());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedQueryStrings(): iterable
    {
        yield 'unknown sort' => ['sort=price'];
        yield 'unknown status' => ['status=abandoned'];
        yield 'limit 0' => ['limit=0'];
        yield 'limit 101' => ['limit=101'];
        yield 'limit not a number' => ['limit=ten'];
        yield 'negative offset' => ['offset=-1'];
        yield 'unknown order' => ['order=up'];
        yield 'shelf not an id' => ['shelf=abc'];
        yield 'shelf 0' => ['shelf=0'];
        yield 'long search' => ['q=' . str_repeat('a', 256)];
    }

    #[DataProvider('refusedQueryStrings')]
    public function testARefusedQueryStringIsABadRequest(string $queryString): void
    {
        try {
            $this->bind($queryString);
            $this->fail(sprintf('"%s" must be refused.', $queryString));
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(Response::HTTP_BAD_REQUEST, $e->getStatusCode(), $e->getMessage());
        }
    }
}
