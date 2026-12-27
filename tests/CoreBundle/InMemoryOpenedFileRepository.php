<?php

namespace App\Tests\CoreBundle;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Repository\OpenedFileRepository;

/**
 * OpenedFileRepository for the tests, which run without a database.
 */
class InMemoryOpenedFileRepository extends OpenedFileRepository
{
    /** @var list<array{user: int, fileManager: string, path: string, position: ?int, duration: ?int, updatedAt: \DateTimeImmutable}> the last saved last */
    public array $rows = [];

    /** @noinspection PhpMissingParentConstructorInspection the parent needs a ManagerRegistry */
    public function __construct()
    {
    }

    public function saveOpened(User $user, string $fileManager, string $path): void
    {
        $row = array_find($this->of($user, $fileManager), static fn (array $row): bool => $row['path'] === $path);
        $this->put($user, $fileManager, $path, $row['position'] ?? null, $row['duration'] ?? null);
    }

    public function savePosition(User $user, string $fileManager, string $path, int $position, int $duration): void
    {
        $this->put($user, $fileManager, $path, $position, $duration);
    }

    public function findPosition(User $user, string $fileManager, string $path): ?array
    {
        $row = array_find($this->of($user, $fileManager), static fn (array $row): bool => $row['path'] === $path && $row['position'] !== null);

        return $row === null ? null : ['position' => $row['position'], 'duration' => $row['duration']];
    }

    public function findPositionsIn(User $user, string $fileManager, string $folder): array
    {
        $rows = array_filter($this->of($user, $fileManager), static fn (array $row): bool => dirname($row['path']) === $folder && $row['position'] !== null);

        return array_values(array_map(static fn (array $row): array => array_intersect_key($row, ['path' => 0, 'position' => 0, 'duration' => 0]), $rows));
    }

    public function findRecent(User $user, string $fileManager, int $limit): array
    {
        $rows = array_slice(array_reverse($this->of($user, $fileManager)), 0, $limit);

        return array_map(static fn (array $row): array => array_diff_key($row, ['user' => 0, 'fileManager' => 0]), $rows);
    }

    public function remove(User $user, string $fileManager, string $path): void
    {
        $this->rows = array_values(array_filter(
            $this->rows,
            static fn (array $row): bool => [$row['user'], $row['fileManager'], $row['path']] !== [$user->getId(), $fileManager, $path],
        ));
    }

    public function clear(User $user, string $fileManager): void
    {
        $this->rows = array_values(array_filter(
            $this->rows,
            static fn (array $row): bool => [$row['user'], $row['fileManager']] !== [$user->getId(), $fileManager],
        ));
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
        $this->rows = array_values(array_filter($this->rows, static fn (array $row): bool => !self::isAtOrBelow($row, $fileManager, $path)));
    }

    private function put(User $user, string $fileManager, string $path, ?int $position, ?int $duration): void
    {
        $this->remove($user, $fileManager, $path);
        $this->rows[] = [
            'user' => $user->getId(),
            'fileManager' => $fileManager,
            'path' => $path,
            'position' => $position,
            'duration' => $duration,
            'updatedAt' => new \DateTimeImmutable('2026-12-26 20:00:00'),
        ];
    }

    /**
     * @return list<array{user: int, fileManager: string, path: string, position: ?int, duration: ?int, updatedAt: \DateTimeImmutable}>
     */
    private function of(User $user, string $fileManager): array
    {
        return array_values(array_filter($this->rows, static fn (array $row): bool => $row['user'] === $user->getId() && $row['fileManager'] === $fileManager));
    }

    /**
     * @param array{fileManager: string, path: string} $row
     */
    private static function isAtOrBelow(array $row, string $fileManager, string $path): bool
    {
        return $row['fileManager'] === $fileManager && ($row['path'] === $path || str_starts_with($row['path'], $path . '/'));
    }
}
