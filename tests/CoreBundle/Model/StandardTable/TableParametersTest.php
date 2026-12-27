<?php

namespace App\Tests\CoreBundle\Model\StandardTable;

use App\CoreBundle\Model\StandardTable\TableParameters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

class TableParametersTest extends TestCase
{
    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function filters(): iterable
    {
        yield 'none' => [[]];
        yield 'what the tables send' => [[
            'title' => [['operator' => 'like', 'value' => 'a'], ['operator' => 'empty']],
            'score' => [['operator' => 'eq', 'value' => '8'], ['operator' => 'gte', 'value' => '-1.5'], ['operator' => 'between', 'value' => ['1', '5']]],
            'status' => [['operator' => 'in', 'value' => ['watching', '1']]],
            'completed' => [['operator' => 'dateRange', 'value' => ['2026-12-01', '2026-12-31']], ['operator' => 'dateExact', 'value' => '2026-12-01']],
        ]];
        yield 'one rule without its list' => [['title' => ['operator' => 'like', 'value' => 'a']]];
        yield 'a rule without a value' => [['score' => [['operator' => 'gte'], ['operator' => 'between', 'value' => '']]]];
        yield 'a date with a time' => [['completed' => [['operator' => 'fromDate', 'value' => '2026-12-01 10:00:00']]]];
    }

    /**
     * @param array<mixed> $filters
     */
    #[DataProvider('filters')]
    public function testTheFiltersOfTheTablesAreAccepted(array $filters): void
    {
        $this->assertSame([], $this->violations(new TableParameters()->setFilters($filters)));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function wrongFilters(): iterable
    {
        yield 'a text' => ['abc'];
        yield 'a list of texts' => [['abc']];
        yield 'an unknown operator' => [[['operator' => 'drop', 'value' => 'a']]];
        yield 'a list as the operator' => [[['operator' => ['like'], 'value' => 'a']]];
        yield 'a list as a text' => [[['operator' => 'like', 'value' => ['a', 'b']]]];
        yield 'a text as a number' => [[['operator' => 'gt', 'value' => 'abc']]];
        yield 'one end of a range' => [[['operator' => 'between', 'value' => ['1']]]];
        yield 'a range with names' => [[['operator' => 'dateRange', 'value' => ['a' => '2026-01-01', 'b' => '2026-02-01']]]];
        yield 'a text as a list' => [[['operator' => 'in', 'value' => 'a']]];
        yield 'a text as a date' => [[['operator' => 'dateExact', 'value' => 'garbage']]];
        yield 'a day that does not exist' => [[['operator' => 'fromDate', 'value' => '2026-02-30']]];
    }

    #[DataProvider('wrongFilters')]
    public function testAnythingElseIsRefused(mixed $rules): void
    {
        $this->assertSame(['filters'], $this->violations(new TableParameters()->setFilters(['column' => $rules])));
    }

    public function testThePageHasLimits(): void
    {
        $this->assertSame([], $this->violations(new TableParameters()->setPageSize(100)->setCurrent(1)));
        $this->assertSame(['pageSize'], $this->violations(new TableParameters()->setPageSize(101)));
        $this->assertSame(['current'], $this->violations(new TableParameters()->setCurrent(\PHP_INT_MAX)));
    }

    /**
     * @return list<string> the wrong properties
     */
    private function violations(TableParameters $params): array
    {
        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($params);

        return array_map(static fn ($violation): string => $violation->getPropertyPath(), iterator_to_array($violations, false));
    }
}
