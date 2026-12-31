<?php

namespace App\Tests\CoreBundle\Model\Metadata;

use App\BooksBundle\Controller\ApiBooksController;
use App\BooksBundle\Model\Api\BookListQuery;
use App\CoreBundle\Model\Metadata\ContentRating;
use App\CoreBundle\Model\Metadata\MetadataFilter;
use App\CoreBundle\Model\Metadata\MetadataStatus;
use App\MangaBundle\Controller\ApiSeriesController;
use App\MangaBundle\Model\Api\SeriesListQuery;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Parameter;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadataFactory;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The filters by the metadata of the series: what a name matches in the JSON of its column, the conditions they add, and
 * how the two lists read them from the query string.
 */
class MetadataFilterTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, string, bool}> a name, the column as MySQL writes it as text, whether it is in it
     */
    public static function names(): iterable
    {
        yield 'one of them' => ['Slice of Life', '["Comedy", "Slice of Life"]', true];
        yield 'a part of a word' => ['Drama', '["Melodrama"]', false];
        yield 'the start of a name' => ['Shounen', '["Shounen Ai"]', false];
        yield 'the end of a name' => ['Life', '["Slice of Life"]', false];
        yield 'another case' => ['comedy', '["Comedy"]', false];
        yield 'two names' => ['Comedy, Drama', '["Comedy", "Drama"]', false];
        yield 'quotes' => ['Aki "The Pen" Author', '["Aki \"The Pen\" Author"]', true];
        yield 'an apostrophe' => ["Mary O'Author", '["Mary O\'Author"]', true];
        yield 'accents' => ['Zoë Écrivain', '["Zoë Écrivain"]', true];
        yield 'other letters' => ['作者', '["作者"]', true];
        yield 'a percent sign' => ['100%', '["100%"]', true];
        yield 'a percent sign is not a wildcard' => ['A%r', '["Author"]', false];
        yield 'an underscore' => ['slice_of_life', '["slice_of_life"]', true];
        yield 'an underscore is not a wildcard' => ['slice_of_life', '["slice of life"]', false];
        yield 'a backslash' => ['A\\B', '["A\\\\B"]', true];
        yield 'a slash' => ['A/B', '["A/B"]', true];
    }

    #[DataProvider('names')]
    public function testANameInAColumn(string $name, string $column, bool $expected): void
    {
        $this->assertSame($expected, self::like(MetadataFilter::has($name), $column));
    }

    public function testAWordInAColumn(): void
    {
        $this->assertTrue(self::like(MetadataFilter::contains('"The'), '["Aki \"The Pen\" Author"]'));
        $this->assertTrue(self::like(MetadataFilter::contains('uth'), '["Aki Author"]'));
        $this->assertFalse(self::like(MetadataFilter::contains('"Aki'), '["Aki Author"]'), 'The quotes around a name are not a part of it');
        $this->assertFalse(self::like(MetadataFilter::contains('['), '["Aki Author"]'), 'Nor are the brackets of the list');
        $this->assertTrue(self::like(MetadataFilter::contains('['), '["Aki [A] Author"]'));
    }

    public function testTheConditions(): void
    {
        $this->assertSame([null, []], self::conditions(new MetadataFilter()));
        $this->assertTrue(new MetadataFilter(genre: ' , ')->isEmpty());

        [$where, $parameters] = self::conditions(new MetadataFilter(' Comedy,Slice of Life,', 'Aki "A" Author', MetadataStatus::Releasing, ContentRating::Safe, false));

        $this->assertSame('m.genres LIKE :genre0 AND m.genres LIKE :genre1 AND m.authors LIKE :author AND m.status = :seriesStatus AND m.contentRating = :contentRating AND m.licensed = :licensed', $where, 'All of them, and every genre');
        $this->assertSame([
            'genre0' => '%"Comedy"%',
            'genre1' => '%"Slice of Life"%',
            'author' => '%"Aki \\\\"A\\\\" Author"%',
            'seriesStatus' => MetadataStatus::Releasing,
            'contentRating' => ContentRating::Safe,
            'licensed' => false,
        ], $parameters, 'What the user wrote is only in the parameters');
        foreach ([new MetadataFilter(genre: 'A'), new MetadataFilter(author: 'A'), new MetadataFilter(seriesStatus: MetadataStatus::Hiatus), new MetadataFilter(contentRating: ContentRating::Safe), new MetadataFilter(licensed: false)] as $filter) {
            $this->assertFalse($filter->isEmpty());
        }
    }

    public function testTheValuesToChooseFrom(): void
    {
        $nothing = ['genres' => [], 'authors' => [], 'status' => null, 'contentRating' => null, 'licensed' => null, 'type' => null];

        $this->assertSame(['genres' => [], 'authors' => [], 'statuses' => [], 'content_ratings' => [], 'licensed' => [], 'types' => []], MetadataFilter::values([]));
        $this->assertSame([
            'genres' => ['Comedy', 'Drama'],
            'authors' => ['Aki Author'],
            'statuses' => ['releasing'],
            'content_ratings' => ['safe', 'erotica'],
            'licensed' => [true, false],
            'types' => ['manga'],
        ], MetadataFilter::values([
            $nothing,
            ['genres' => ['Comedy', 'Drama'], 'status' => MetadataStatus::Releasing, 'contentRating' => ContentRating::Safe, 'licensed' => true, 'type' => 'manga'] + $nothing,
            ['genres' => ['Drama'], 'authors' => ['Aki Author'], 'status' => MetadataStatus::Releasing, 'contentRating' => ContentRating::Erotica, 'licensed' => false, 'type' => 'manga'] + $nothing,
        ]), 'Each one once');
    }

    /**
     * @return iterable<string, array{class-string, string, class-string}>
     */
    public static function lists(): iterable
    {
        yield 'the manga' => [ApiSeriesController::class, 'list', SeriesListQuery::class];
        yield 'the books' => [ApiBooksController::class, 'apiBooksAll', BookListQuery::class];
    }

    #[DataProvider('lists')]
    public function testTheQueryStringOfAList(string $controller, string $action, string $listQuery): void
    {
        [$list, $filter] = self::bind($controller, $action, 'q=moon&genre=Comedy,Drama&author=Aki+Author&series_status=hiatus&content_rating=safe&licensed=false', $listQuery);

        $this->assertInstanceOf($listQuery, $list);
        $this->assertSame('moon', $list->q);
        $this->assertEquals(new MetadataFilter('Comedy,Drama', 'Aki Author', MetadataStatus::Hiatus, ContentRating::Safe, false), $filter);
        $this->assertEquals(new MetadataFilter(), self::bind($controller, $action, '', $listQuery)[1]);

        foreach (['series_status=read', 'content_rating=all', 'author=' . str_repeat('a', 256), 'genre=%FF'] as $refused) {
            try {
                self::bind($controller, $action, $refused, $listQuery);
                $this->fail("Accepted: $refused");
            } catch (HttpExceptionInterface $e) {
                $this->assertSame(Response::HTTP_BAD_REQUEST, $e->getStatusCode());
            }
        }
    }

    /**
     * The two arguments of an action that come from the query string, as the kernel gives them.
     *
     * @return list<object>
     */
    private static function bind(string $controller, string $action, string $queryString, string $listQuery): array
    {
        self::bootKernel();
        $resolver = static::getContainer()->get('argument_resolver.request_payload');
        $request = Request::create('/?' . $queryString);
        $arguments = [];
        foreach (new ArgumentMetadataFactory()->createArgumentMetadata([$controller, $action], new \ReflectionMethod($controller, $action)) as $argument) {
            if (in_array($argument->getType(), [$listQuery, MetadataFilter::class], true)) {
                array_push($arguments, ...$resolver->resolve($request, $argument));
            }
        }
        $event = new ControllerArgumentsEvent(self::$kernel, static fn (): null => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);
        $resolver->onKernelControllerArguments($event);

        return $event->getArguments();
    }

    /**
     * @return array{?string, array<string, mixed>} the WHERE and its parameters
     */
    private static function conditions(MetadataFilter $filter): array
    {
        $qb = new QueryBuilder(self::createStub(EntityManagerInterface::class));
        $filter->apply($qb, 'm');
        $parameters = [];
        foreach ($qb->getParameters() as $parameter) {
            self::assertInstanceOf(Parameter::class, $parameter);
            $parameters[$parameter->getName()] = $parameter->getValue();
        }
        self::assertSame($parameters === [], $filter->isEmpty());

        return [$qb->getDQLPart('where') === null ? null : (string) $qb->getDQLPart('where'), $parameters];
    }

    /**
     * LIKE as MySQL does it on a JSON column: the case counts, and a backslash takes the next character as it is.
     */
    private static function like(string $pattern, string $text): bool
    {
        $regex = preg_replace_callback('/\\\\(.)|(.)/su', static fn (array $match): string => match (true) {
            isset($match[2]) && $match[2] === '%' => '.*',
            isset($match[2]) && $match[2] === '_' => '.',
            default => preg_quote($match[2] ?? $match[1], '/'),
        }, $pattern);

        return preg_match('/^' . $regex . '\z/su', $text) === 1;
    }
}
