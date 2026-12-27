<?php

namespace App\CoreBundle\Model\StandardTable;

use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Serializer\Attribute\SerializedPath;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

class TableParameters
{
    /** The largest page of the size selector (BaseTable.jsx) */
    public const int MAX_PAGE_SIZE = 100;

    #[Assert\Positive]
    #[Assert\LessThanOrEqual(self::MAX_PAGE_SIZE)]
    #[SerializedPath('[pagination][pageSize]')]
    private int $pageSize = 10;

    #[Assert\Positive]
    #[Assert\LessThanOrEqual(1_000_000)]
    #[SerializedPath('[pagination][current]')]
    private int $current = 1;

    #[Assert\PositiveOrZero]
    #[SerializedPath('[pagination][total]')]
    private int $total = 0;

    #[SerializedPath('[sorter][field]')]
    private ?string $sorterField = null;

    #[SerializedPath('[sorter][order]')]
    private ?string $sorterOrder = null;

    #[SerializedName('filters')]
    private array $filters = [];

    public function getPageSize(): int
    {
        return $this->pageSize;
    }

    public function setPageSize(int $pageSize): static
    {
        $this->pageSize = $pageSize;
        return $this;
    }

    public function getCurrent(): int
    {
        return $this->current;
    }

    public function setCurrent(int $current): static
    {
        $this->current = $current;
        return $this;
    }

    public function getTotal(): int
    {
        return $this->total;
    }

    public function setTotal(int $total): static
    {
        $this->total = $total;
        return $this;
    }

    public function getSorterField(): ?string
    {
        return $this->sorterField;
    }

    public function setSorterField(?string $sorterField): static
    {
        $this->sorterField = $sorterField;
        return $this;
    }

    public function getSorterOrder(): ?string
    {
        return $this->sorterOrder;
    }

    public function setSorterOrder(?string $sorterOrder): static
    {
        $this->sorterOrder = $sorterOrder;
        return $this;
    }

    public function getFilters(): array
    {
        return $this->filters;
    }

    public function setFilters(array $filters): static
    {
        $this->filters = $filters;
        return $this;
    }

    /**
     * Each column has a rule {operator, value} or a list of rules, whose value has the shape that the operator needs.
     */
    #[Assert\Callback]
    public function validateFilters(ExecutionContextInterface $context): void
    {
        foreach ($this->filters as $rules) {
            if (isset($rules['operator'])) {
                $rules = [$rules];
            }
            if (!is_array($rules) || !array_all($rules, self::isRule(...))) {
                $context->buildViolation('This is not a filter of a table.')->atPath('filters')->addViolation();

                return;
            }
        }
    }

    private static function isRule(mixed $rule): bool
    {
        if (!is_array($rule)) {
            return false;
        }
        $value = $rule['value'] ?? null;
        // A rule without a value is skipped
        $isEmpty = $value === null || $value === '';
        $isPairOf = static fn (callable $check): bool => is_array($value) && array_is_list($value) && count($value) === 2 && array_all($value, $check);

        return match ($rule['operator'] ?? 'exact') {
            'null', 'notNull', 'empty', 'notEmpty' => true,
            'like', 'notLike', 'startsWith', 'endsWith', 'exact', 'eq', 'neq' => $isEmpty || is_scalar($value),
            'gt', 'gte', 'lt', 'lte' => $isEmpty || is_numeric($value),
            'between' => $isEmpty || $isPairOf(static fn (mixed $number): bool => is_numeric($number)),
            'in' => $isEmpty || is_array($value) && array_all($value, static fn (mixed $item): bool => is_scalar($item)),
            'dateExact', 'fromDate', 'toDate' => $isEmpty || self::isDate($value),
            'dateRange' => $isEmpty || $isPairOf(self::isDate(...)),
            default => false,
        };
    }

    /**
     * "YYYY-MM-DD", also with a time.
     */
    private static function isDate(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})( \d{2}:\d{2}:\d{2})?$/D', $value, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }
}
