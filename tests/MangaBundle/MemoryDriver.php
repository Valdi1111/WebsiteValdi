<?php

namespace App\Tests\MangaBundle;

use Doctrine\DBAL\Driver\AbstractMySQLDriver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;

/**
 * A MySQL driver without a server: it applies what Doctrine writes to tables in memory, with the unique keys of the manga
 * and the deletion of what hangs on a row, and every query finds nothing. With it a test sees whether the order in which
 * the real unit of work writes is one that MySQL takes.
 */
final class MemoryDriver extends AbstractMySQLDriver implements Connection
{
    private const array UNIQUE = [
        'manga_series' => ['library_id', 'path'],
        'manga_part' => ['series_id', 'path'],
        'manga_progress' => ['part_id', 'user_id'],
        'manga_part_metadata' => ['part_id'],
        'manga_series_metadata' => ['series_id'],
    ];
    /** Tables and column of the rows that go with one */
    private const array CASCADE = [
        'manga_series' => ['series_id', ['manga_part', 'manga_series_metadata']],
        'manga_part' => ['part_id', ['manga_progress', 'manga_part_metadata']],
    ];

    /** @var array<string, list<array<string, mixed>>> by table */
    public array $rows = [];

    private int $lastId = 0;

    public function connect(array $params): Connection
    {
        return $this;
    }

    public function record(string $sql, array $params = []): Result
    {
        if (preg_match('/^INSERT INTO `?(\w+)`? \((.+?)\) VALUES/', $sql, $match) === 1) {
            $row = array_combine(explode(', ', $match[2]), $params);
            $this->rows[$match[1]][] = isset($row['part_id']) || (isset($row['series_id']) && $match[1] !== 'manga_part') ? $row : $row + ['id' => ++$this->lastId];
            $this->assertUnique($match[1]);
        } elseif (preg_match('/^UPDATE `?(\w+)`? SET (.+) WHERE (.+)$/', $sql, $match) === 1) {
            $values = array_combine(self::columns($match[2], ', '), array_slice($params, 0, substr_count($match[2], '?')));
            foreach ($this->matching($match[1], $match[3], array_slice($params, count($values))) as $index) {
                $this->rows[$match[1]][$index] = $values + $this->rows[$match[1]][$index];
            }
            $this->assertUnique($match[1]);
        } elseif (preg_match('/^DELETE FROM `?(\w+)`? WHERE (.+)$/', $sql, $match) === 1) {
            foreach ($this->matching($match[1], $match[2], $params) as $index) {
                $this->delete($match[1], $index);
            }
        }

        return new class implements Result {
            public function fetchNumeric(): array|false
            {
                return false;
            }

            public function fetchAssociative(): array|false
            {
                return false;
            }

            public function fetchOne(): mixed
            {
                return false;
            }

            public function fetchAllNumeric(): array
            {
                return [];
            }

            public function fetchAllAssociative(): array
            {
                return [];
            }

            public function fetchFirstColumn(): array
            {
                return [];
            }

            public function rowCount(): int
            {
                return 1;
            }

            public function columnCount(): int
            {
                return 0;
            }

            public function free(): void
            {
            }
        };
    }

    /**
     * @return list<string> the names of "a = ?, b = ?"
     */
    private static function columns(string $sql, string $separator): array
    {
        return array_map(static fn (string $part): string => trim(explode(' = ', $part)[0], '` '), explode($separator, $sql));
    }

    /**
     * @param list<mixed> $params
     *
     * @return list<int>
     */
    private function matching(string $table, string $where, array $params): array
    {
        $values = array_combine(self::columns($where, ' AND '), $params);

        return array_keys(array_filter($this->rows[$table] ?? [], static fn (array $row): bool => array_intersect_key($row, $values) == $values));
    }

    private function delete(string $table, int $index): void
    {
        $id = $this->rows[$table][$index]['id'] ?? null;
        unset($this->rows[$table][$index]);
        [$column, $others] = self::CASCADE[$table] ?? ['', []];
        foreach ($others as $other) {
            foreach (array_keys(array_filter($this->rows[$other] ?? [], static fn (array $row): bool => $row[$column] === $id)) as $child) {
                $this->delete($other, $child);
            }
        }
    }

    private function assertUnique(string $table): void
    {
        if (!isset(self::UNIQUE[$table])) {
            return;
        }
        $keys = array_map(static fn (array $row): string => implode(' ', array_map(static fn (string $column): string => (string) $row[$column], self::UNIQUE[$table])), $this->rows[$table]);
        if (count($keys) !== count(array_unique($keys))) {
            throw new \RuntimeException(sprintf('Duplicate entry in %s: %s', $table, implode(', ', array_diff_assoc($keys, array_unique($keys)))));
        }
    }

    public function prepare(string $sql): Statement
    {
        return new class($sql, $this->record(...)) implements Statement {
            /** @var array<int|string, mixed> */
            private array $params = [];

            public function __construct(private readonly string $sql, private readonly \Closure $record)
            {
            }

            public function bindValue(int|string $param, mixed $value, ParameterType $type): void
            {
                $this->params[$param] = $value;
            }

            public function execute(): Result
            {
                return ($this->record)($this->sql, array_values($this->params));
            }
        };
    }

    public function query(string $sql): Result
    {
        return $this->record($sql);
    }

    public function quote(string $value): string
    {
        return "'" . addslashes($value) . "'";
    }

    public function exec(string $sql): int
    {
        $this->record($sql);

        return 1;
    }

    public function lastInsertId(): int
    {
        return $this->lastId;
    }

    public function beginTransaction(): void
    {
    }

    public function commit(): void
    {
    }

    public function rollBack(): void
    {
    }

    public function getNativeConnection(): object
    {
        return $this;
    }

    public function getServerVersion(): string
    {
        return '8.4.0';
    }
}
