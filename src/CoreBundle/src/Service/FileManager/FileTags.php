<?php

namespace App\CoreBundle\Service\FileManager;

use App\CoreBundle\Entity\FileTag;
use App\CoreBundle\Entity\OpenedFile;
use App\CoreBundle\Exception\FileManagerException;
use App\CoreBundle\Model\FileManager\FileTagColor;
use App\CoreBundle\Repository\FileTagRepository;
use App\CoreBundle\Repository\TaggedFileRepository;

/**
 * The tags on the files and folders of the file managers. They are in the database: no file is written.
 *
 * $fileManager is the key of a root and the paths are the ones that FileManagerRoot gives. Who may change the tags, and
 * which paths exist, is for the caller to check.
 */
final readonly class FileTags
{
    public function __construct(
        private FileTagRepository    $tags,
        private TaggedFileRepository $files,
    ) {
    }

    /**
     * The tags of a file manager by name, each with how many files and folders have it.
     *
     * @return list<array{id: int, name: string, color: FileTagColor, count: int}>
     */
    public function all(string $fileManager): array
    {
        return $this->tags->findAllOf($fileManager);
    }

    /**
     * Adds to the entries of an answer the ids of their tags, as `tags`.
     *
     * @param list<array<string, mixed>> $entries as FileManagerTrait::jsonFile() and jsonFolder() give them
     * @param ?string                    $folder  the one all of them are right inside: it is asked for instead of each path
     *
     * @return list<array<string, mixed>>
     */
    public function on(string $fileManager, array $entries, ?string $folder = null): array
    {
        if ($entries === []) {
            return [];
        }
        $tags = $folder === null
            ? $this->files->findTagsOf($fileManager, array_column($entries, 'key'))
            : $this->files->findTagsIn($fileManager, $folder);

        return array_map(static fn (array $entry): array => [...$entry, 'tags' => $tags[$entry['key']] ?? []], $entries);
    }

    /**
     * @param non-empty-list<int> $tags
     *
     * @return list<string> the paths with every one of the tags
     */
    public function pathsWith(string $fileManager, array $tags): array
    {
        return $this->files->findPathsWith($fileManager, $tags);
    }

    /**
     * Adds tags to files and folders, and takes tags off them.
     *
     * @param list<string> $paths
     * @param list<string> $names  of the tags to add: one that does not exist is made
     * @param list<int>    $remove
     *
     * @throws FileManagerException 400 for a name that cannot be one, 409 for a path that is too long
     */
    public function change(string $fileManager, array $paths, array $names, array $remove): void
    {
        $names = array_map(self::name(...), $names);
        if ($names !== []) {
            foreach ($paths as $path) {
                if (mb_strlen($path) > OpenedFile::PATH_MAX_LENGTH) {
                    throw FileManagerException::conflict(sprintf('The path of "%s" is too long to have tags.', basename($path)));
                }
            }
        }

        $add = [];
        foreach ($names as $name) {
            $add[] = $this->tags->add($fileManager, $name, $this->nextColor($fileManager));
        }
        if ($add !== []) {
            $this->files->add($fileManager, array_values(array_unique($add)), $paths);
        }
        if ($remove !== []) {
            $this->files->remove($fileManager, $remove, $paths);
        }
    }

    /**
     * @throws FileManagerException 400 for a name or a color that cannot be one, 404 for a tag that is gone, 409 for a
     *                              name in use
     */
    public function edit(string $fileManager, int $id, string $name, string $color): void
    {
        $name = self::name($name);
        $color = FileTagColor::tryFrom($color) ?? throw FileManagerException::badRequest('This is not a color of the tags.');
        if (!array_any($this->all($fileManager), static fn (array $tag): bool => $tag['id'] === $id)) {
            throw FileManagerException::notFound('This tag does not exist any more.');
        }
        if (!$this->tags->change($fileManager, $id, $name, $color)) {
            throw FileManagerException::conflict(sprintf('There is already a tag called "%s".', $name));
        }
    }

    /**
     * Also takes it off every file.
     */
    public function delete(string $fileManager, int $id): void
    {
        $this->tags->remove($fileManager, $id);
    }

    /**
     * After a file or a folder got another path.
     */
    public function move(string $fileManager, string $from, string $to): void
    {
        $this->files->move($fileManager, $from, $to);
    }

    /**
     * After a file was copied.
     */
    public function copy(string $fileManager, string $from, string $to): void
    {
        $this->files->copy($fileManager, $from, $to);
    }

    /**
     * After a file or a folder was deleted.
     */
    public function forget(string $fileManager, string $path): void
    {
        $this->files->forget($fileManager, $path);
    }

    /**
     * @throws FileManagerException
     */
    private static function name(string $name): string
    {
        $name = trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', $name));
        if ($name === '') {
            throw FileManagerException::badRequest('A tag needs a name.');
        }
        if (mb_strlen($name) > FileTag::NAME_MAX_LENGTH) {
            throw FileManagerException::badRequest(sprintf('The name of a tag is too long: at most %d characters.', FileTag::NAME_MAX_LENGTH));
        }

        return $name;
    }

    private function nextColor(string $fileManager): FileTagColor
    {
        $used = array_count_values(array_map(static fn (array $tag): string => $tag['color']->value, $this->all($fileManager)));
        $colors = FileTagColor::cases();
        // Stable: among equals the first one of the enum
        usort($colors, static fn (FileTagColor $a, FileTagColor $b): int => ($used[$a->value] ?? 0) <=> ($used[$b->value] ?? 0));

        return $colors[0];
    }
}
