<?php

namespace App\MangaBundle\Model\Ignore;

use App\MangaBundle\Exception\MangaException;

/**
 * The .mangaignore files that count in a folder of a library: its own, and the ones of the folders above it. Each one is
 * asked by itself, so one cannot bring back what another one ignores.
 */
final readonly class IgnoreRules
{
    /**
     * @param string                    $folder from the folder of the library, "" for that one
     * @param array<string, IgnoreFile> $files  by the folder they are in
     */
    private function __construct(private string $root, private string $folder, private array $files)
    {
    }

    /**
     * @param string $root the folder of a library
     *
     * @throws MangaException when its file cannot be read
     */
    public static function of(string $root): self
    {
        return new self($root, '', array_filter(['' => self::read($root, '')]));
    }

    /**
     * The rules in a folder of a library, null when it is ignored.
     *
     * @param string $path from the folder of the library
     *
     * @throws MangaException when a file cannot be read
     */
    public static function at(string $root, string $path): ?self
    {
        $rules = self::of($root);
        foreach (explode('/', $path) as $name) {
            $rules = $rules->enter($name);
            if ($rules instanceof IgnoreMatch) {
                return null;
            }
        }

        return $rules;
    }

    /**
     * What ignores a file of this folder.
     */
    public function match(string $name): ?IgnoreMatch
    {
        return $this->find($name, false);
    }

    /**
     * The rules in a folder of this one, or what ignores that folder.
     *
     * @throws MangaException when its file cannot be read
     */
    public function enter(string $name): self|IgnoreMatch
    {
        $match = $this->find($name, true);
        if ($match !== null) {
            return $match;
        }
        $folder = self::join($this->folder, $name);
        $file = self::read($this->root, $folder);
        if ($file?->isEmpty()) {
            return new IgnoreMatch(self::join($folder, IgnoreFile::NAME), null);
        }

        return new self($this->root, $folder, $file === null ? $this->files : $this->files + [$folder => $file]);
    }

    /**
     * The file of a folder, null without one. A link is left out, as everywhere in a library.
     *
     * @throws MangaException
     */
    public static function read(string $root, string $folder): ?IgnoreFile
    {
        $path = self::join($folder, IgnoreFile::NAME);
        if (is_link($root . '/' . $path) || !is_file($root . '/' . $path)) {
            return null;
        }
        $content = @file_get_contents($root . '/' . $path);

        return $content === false ? throw MangaException::unreadable(sprintf('The file "%s" cannot be read.', $path)) : new IgnoreFile($content);
    }

    private function find(string $name, bool $isFolder): ?IgnoreMatch
    {
        $path = self::join($this->folder, $name);
        foreach ($this->files as $folder => $file) {
            $folder = (string) $folder;
            // Only the one of the library can be empty here: enter() stops at the others
            $rule = $file->isEmpty() ? null : $file->match($folder === '' ? $path : substr($path, strlen($folder) + 1), $isFolder);
            if ($rule !== null || $file->isEmpty()) {
                return new IgnoreMatch(self::join($folder, IgnoreFile::NAME), $rule);
            }
        }

        return null;
    }

    private static function join(string $folder, string $name): string
    {
        return $folder === '' ? $name : $folder . '/' . $name;
    }
}
