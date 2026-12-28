<?php

namespace App\MangaBundle\Model\Ignore;

use Symfony\Component\Finder\Gitignore;

/**
 * The content of a .mangaignore, read as if there were no other one: the rules of a .gitignore, for the paths below the
 * folder it is in. The last line that speaks of a path decides. A file with nothing inside ignores its whole folder.
 */
final readonly class IgnoreFile
{
    public const string NAME = '.mangaignore';

    /** @var list<array{line: string, regex: string, negated: bool, folders: bool}> the last line first */
    private array $rules;

    public function __construct(public string $content)
    {
        $rules = [];
        foreach (preg_split('/^\xEF\xBB\xBF|\r\n?|\n/', $content) as $line) {
            $negated = str_starts_with($line, '!');
            // Spaces at the end count only after a backslash
            $rule = (string) preg_replace('/(?<!\\\\)((?:\\\\\\\\)*+) +$/', '$1', $negated ? substr($line, 1) : $line);
            $folders = str_ends_with($rule, '/');
            $rule = $folders ? substr($rule, 0, -1) : $rule;
            if ($rule === '' || str_starts_with($line, '#')) {
                continue;
            }
            // After the "!" that was taken away these are plain characters
            $rule = $negated && in_array($rule[0], ['#', '!'], true) ? '\\' . $rule : $rule;
            array_unshift($rules, ['line' => $line, 'regex' => Gitignore::toRegex($rule), 'negated' => $negated, 'folders' => $folders]);
        }
        $this->rules = $rules;
    }

    public function isEmpty(): bool
    {
        return trim($this->content, "\xEF\xBB\xBF \t\r\n") === '';
    }

    /**
     * The line that ignores a path, null when none does. It says nothing of what is inside an ignored folder: whoever
     * asks goes down from the top.
     *
     * @param string $path below the folder of the file
     */
    public function match(string $path, bool $isFolder): ?string
    {
        foreach ($this->rules as $rule) {
            // The expression also matches what is below the path of the rule
            if (($isFolder || !$rule['folders']) && preg_match($rule['regex'], $path, $match) === 1 && $match[0] === $path) {
                return $rule['negated'] ? null : $rule['line'];
            }
        }

        return null;
    }

    /**
     * The same file, with a line for each of these paths unless it is already ignored.
     *
     * @param array<string, bool> $paths whether each one is a folder
     */
    public function ignore(array $paths): self
    {
        // The keys of an array that look like a number are integers
        $names = array_map(strval(...), array_keys($paths));
        $lines = array_map(self::line(...), $names);
        // One file for all of them: a new one is read again from its start
        $file = $this->without(...array_map(static fn (string $line): string => '!' . $line, $lines));
        $added = [];
        foreach (array_values($paths) as $index => $isFolder) {
            if ($file->match($names[$index], $isFolder) === null) {
                $added[] = $lines[$index];
            }
        }

        return $added === [] ? $file : $file->with(...$added);
    }

    /**
     * The same file, which does not ignore this path: without the line the site wrote, and with an exception to the rule
     * of the user, if there is one.
     */
    public function restore(string $path, bool $isFolder): self
    {
        $file = $this->without(self::line($path));

        return $file->match($path, $isFolder) === null ? $file : $file->with('!' . self::line($path));
    }

    /**
     * The rule of this path only: from the folder of the file, and with no character that means something else.
     */
    private static function line(string $path): string
    {
        return '/' . preg_replace('/[\\\\*?\[\]#! ]/', '\\\\$0', $path);
    }

    private function with(string ...$lines): self
    {
        return new self($this->content . ($this->content === '' || str_ends_with($this->content, "\n") ? '' : "\n") . implode("\n", $lines) . "\n");
    }

    private function without(string ...$lines): self
    {
        $lines = array_flip($lines);

        return new self(implode("\n", array_filter(explode("\n", $this->content), static fn (string $line): bool => !isset($lines[rtrim($line, "\r")]))));
    }
}
