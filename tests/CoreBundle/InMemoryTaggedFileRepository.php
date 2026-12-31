<?php

namespace App\Tests\CoreBundle;

use App\CoreBundle\Repository\TaggedFileRepository;

/**
 * TaggedFileRepository for the tests, which run without a database.
 */
class InMemoryTaggedFileRepository extends TaggedFileRepository
{
    /** @var list<array{fileManager: string, path: string, tag: int}> */
    public array $rows = [];

    /** @noinspection PhpMissingParentConstructorInspection the parent needs a ManagerRegistry */
    public function __construct()
    {
    }

    public function findTagsIn(string $fileManager, string $folder): array
    {
        return $this->byPath($fileManager, static fn (string $path): bool => dirname($path) === $folder);
    }

    public function findTagsOf(string $fileManager, array $paths): array
    {
        return $this->byPath($fileManager, static fn (string $path): bool => in_array($path, $paths, true));
    }

    public function findPathsWith(string $fileManager, array $tags): array
    {
        return array_keys(array_filter(
            $this->byPath($fileManager, static fn (): bool => true),
            static fn (array $of): bool => array_diff($tags, $of) === [],
        ));
    }

    public function add(string $fileManager, array $tags, array $paths): void
    {
        foreach ($tags as $tag) {
            foreach ($paths as $path) {
                $row = ['fileManager' => $fileManager, 'path' => $path, 'tag' => $tag];
                if (!in_array($row, $this->rows, true)) {
                    $this->rows[] = $row;
                }
            }
        }
    }

    public function remove(string $fileManager, array $tags, array $paths): void
    {
        $this->keep(static fn (array $row): bool => $row['fileManager'] !== $fileManager || !in_array($row['path'], $paths, true) || !in_array($row['tag'], $tags, true));
    }

    /**
     * What the foreign key does when a tag is deleted.
     */
    public function removeTag(int $tag): void
    {
        $this->keep(static fn (array $row): bool => $row['tag'] !== $tag);
    }

    public function copy(string $fileManager, string $from, string $to): void
    {
        $this->forget($fileManager, $to);
        $this->add($fileManager, $this->findTagsOf($fileManager, [$from])[$from] ?? [], [$to]);
    }

    public function move(string $fileManager, string $from, string $to): void
    {
        $this->forget($fileManager, $to);
        foreach ($this->rows as &$row) {
            if (self::isAtOrBelow($row, $fileManager, $from)) {
                $row['path'] = $to . substr($row['path'], strlen($from));
            }
        }
    }

    public function forget(string $fileManager, string $path): void
    {
        $this->keep(static fn (array $row): bool => !self::isAtOrBelow($row, $fileManager, $path));
    }

    /**
     * @param \Closure(array{fileManager: string, path: string, tag: int}): bool $isKept
     */
    private function keep(\Closure $isKept): void
    {
        $this->rows = array_values(array_filter($this->rows, $isKept));
    }

    /**
     * @param \Closure(string): bool $isAsked
     *
     * @return array<string, list<int>>
     */
    private function byPath(string $fileManager, \Closure $isAsked): array
    {
        $tags = [];
        foreach ($this->rows as $row) {
            if ($row['fileManager'] === $fileManager && $isAsked($row['path'])) {
                $tags[$row['path']][] = $row['tag'];
            }
        }

        return $tags;
    }

    /**
     * @param array{fileManager: string, path: string} $row
     */
    private static function isAtOrBelow(array $row, string $fileManager, string $path): bool
    {
        return $row['fileManager'] === $fileManager && ($row['path'] === $path || str_starts_with($row['path'], $path . '/'));
    }
}
