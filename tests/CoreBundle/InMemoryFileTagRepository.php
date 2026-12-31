<?php

namespace App\Tests\CoreBundle;

use App\CoreBundle\Model\FileManager\FileTagColor;
use App\CoreBundle\Repository\FileTagRepository;
use App\CoreBundle\Service\FileManager\FileTags;

/**
 * FileTagRepository for the tests, which run without a database. As MySQL it takes two names that differ only by their
 * case for the same one.
 */
class InMemoryFileTagRepository extends FileTagRepository
{
    /** @var array<int, array{fileManager: string, name: string, color: FileTagColor}> by id */
    public array $tags = [];

    /** @noinspection PhpMissingParentConstructorInspection the parent needs a ManagerRegistry */
    public function __construct(public readonly InMemoryTaggedFileRepository $files = new InMemoryTaggedFileRepository())
    {
    }

    /**
     * The service with these tags.
     */
    public function service(): FileTags
    {
        return new FileTags($this, $this->files);
    }

    public function findAllOf(string $fileManager): array
    {
        $tags = [];
        foreach ($this->tags as $id => $tag) {
            if ($tag['fileManager'] === $fileManager) {
                $count = count(array_filter($this->files->rows, static fn (array $row): bool => $row['tag'] === $id));
                $tags[] = ['id' => $id, 'name' => $tag['name'], 'color' => $tag['color'], 'count' => $count];
            }
        }
        usort($tags, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $tags;
    }

    public function add(string $fileManager, string $name, FileTagColor $color): int
    {
        $id = $this->idOf($fileManager, $name);
        if ($id === null) {
            $id = max([0, ...array_keys($this->tags)]) + 1;
            $this->tags[$id] = ['fileManager' => $fileManager, 'name' => $name, 'color' => $color];
        }

        return $id;
    }

    public function change(string $fileManager, int $id, string $name, FileTagColor $color): bool
    {
        if (!in_array($this->idOf($fileManager, $name), [null, $id], true)) {
            return false;
        }
        $this->tags[$id] = ['fileManager' => $fileManager, 'name' => $name, 'color' => $color];

        return true;
    }

    public function remove(string $fileManager, int $id): void
    {
        if (($this->tags[$id]['fileManager'] ?? null) === $fileManager) {
            unset($this->tags[$id]);
            $this->files->removeTag($id);
        }
    }

    private function idOf(string $fileManager, string $name): ?int
    {
        return array_find_key($this->tags, static fn (array $tag): bool => $tag['fileManager'] === $fileManager && strcasecmp($tag['name'], $name) === 0);
    }
}
