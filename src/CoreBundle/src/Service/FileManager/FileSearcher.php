<?php

namespace App\CoreBundle\Service\FileManager;

use App\CoreBundle\Exception\FileManagerException;
use App\CoreBundle\Model\FileManager\FileManagerRoot;
use App\CoreBundle\Model\FileManager\FileSearchResult;
use Psr\Clock\ClockInterface;

/**
 * Finds files and folders by name below a folder of a file manager.
 *
 * - Every word of the text must be in the name or in the name of a folder above, in any order, whatever the case and the
 *   accents: "frieren 03" finds "03.mkv" in the folder "Frieren". At least one must be in the name itself, or the name
 *   of a series would list all its episodes. The folders above are the ones down from the root of the file manager, also
 *   when only one folder is searched.
 * - The libraries are on hard disks, with thousands of files: a folder is read once, and its entries are told apart by
 *   what the directory itself says, without a stat() for each. Only the entries returned are looked at one by one.
 * - A search always ends: at most $maxResults entries, and $maxSeconds. The folders near the start come first, so a
 *   search out of time has left out the deepest ones.
 * - What the listings leave out is not found: the folders of the version control systems, the files being uploaded, and
 *   what is neither a file nor a folder. Nor is anything in a folder whose name is not UTF-8: its path cannot be written in the answer.
 * - Links are shown as in the listings. A linked folder is entered only when its target was not searched already and
 *   does not lead back above the folder searched, so nothing is found twice and no loop is possible. A folder that
 *   cannot be read is skipped.
 */
final readonly class FileSearcher
{
    public const int MIN_LENGTH = 2;
    public const int MAX_LENGTH = 200;

    // The folders the listings leave out: the ones of the Finder (Finder::$vcsPatterns) and the files being uploaded
    private const array HIDDEN_FOLDERS = ['.svn', '_svn', 'CVS', '_darcs', '.arch-params', '.monotone', '.bzr', '.git', '.hg', FileManagerRoot::UPLOADS_FOLDER];

    // Matches kept in memory before the worst are dropped
    private const int MAX_CANDIDATES = 5000;
    // Entries of one folder read between two looks at the clock
    private const int CLOCK_EVERY = 1000;

    public function __construct(
        private ClockInterface $clock,
        private int $maxResults = 200,
        private float $maxSeconds = 5.0,
    ) {
    }

    /**
     * @param string $folder an existing folder, as FileManagerRoot::folder() gives it
     *
     * @throws FileManagerException 400 when the text cannot be searched
     */
    public function search(FileManagerRoot $root, string $folder, string $text): FileSearchResult
    {
        $words = self::words($text);
        $start = implode(' ', $words);
        $deadline = $this->time() + $this->maxSeconds;

        // The folders to read: the path inside the root, the real path, and the words that no folder down to it has in its
        // name. A file then only looks for those in its own name: the folders are never compared again for each file
        /** @var \SplQueue<array{string, string, list<string>}> $queue */
        $queue = new \SplQueue();
        $realFolder = (string) realpath($root->absolute($folder));
        $missing = $words;
        foreach (explode('/', $folder) as $name) {
            $missing = self::missing($missing, self::fold($name));
        }
        $queue->enqueue([$folder, $realFolder, $missing]);
        $links = [];
        $read = [];
        $found = [];
        $total = 0;
        $incomplete = false;

        while (!$queue->isEmpty() || $links !== []) {
            if ($queue->isEmpty()) {
                // Last, when their targets have been read by their own path if they are below the folder too
                array_walk($links, static fn (array $link) => $queue->enqueue($link));
                $links = [];
            }
            if ($this->time() >= $deadline) {
                $incomplete = true;
                break;
            }
            [$path, $realPath, $missing] = $queue->dequeue();
            if (isset($read[$realPath])) {
                continue;
            }
            $read[$realPath] = true;

            foreach (self::entries($root->absolute($path)) as $index => $entry) {
                if ($index > 0 && $index % self::CLOCK_EVERY === 0 && $this->time() >= $deadline) {
                    $incomplete = true;
                    break 2;
                }
                $name = $entry->getFilename();
                $entryPath = rtrim($path, '/') . '/' . $name;
                // Looks at the disk only for a link: the type of the others is in the directory
                $isFolder = $entry->hasChildren(true);
                $folded = self::fold($name);
                if ($folded === null || ($isFolder && in_array($name, self::HIDDEN_FOLDERS, true))) {
                    continue;
                }
                if ($isFolder) {
                    $missingBelow = self::missing($missing, $folded);
                    if ($entry->isLink()) {
                        if (!$root->shows(new \SplFileInfo($entry->getPathname()))) {
                            continue;
                        }
                        $target = (string) realpath($entry->getPathname());
                        // As in the folder tree, where such a link has nothing below it
                        if (!str_starts_with($realPath.'/', $target.'/') && !str_starts_with($realFolder.'/', $target.'/')) {
                            $links[] = [$entryPath, $target, $missingBelow];
                        }
                    } else {
                        $queue->enqueue([$entryPath, $realPath . '/' . $name, $missingBelow]);
                    }
                }

                if (self::missing($missing, $folded) !== []) {
                    continue;
                }
                $missingInName = self::missing($words, $folded);
                if (count($missingInName) === count($words)) {
                    continue;
                }
                ++$total;
                $found[] = [
                    'path' => $entryPath,
                    'folder' => $path,
                    'isFolder' => $isFolder,
                    'rank' => self::rank($folded, $start, $missingInName),
                    'depth' => substr_count($entryPath, '/'),
                ];
                if (count($found) >= self::MAX_CANDIDATES) {
                    // Twice the results: some may turn out to be entries that are not shown
                    $found = array_slice(self::sorted($found), 0, 2 * $this->maxResults);
                }
            }
        }

        $entries = [];
        foreach (self::sorted($found) as ['path' => $path, 'folder' => $parent, 'isFolder' => $isFolder]) {
            if (count($entries) === $this->maxResults) {
                break;
            }
            $entry = new \SplFileInfo($root->absolute($path));
            // Only here, where there are few: isFile() is a stat()
            if ($root->shows($entry) && ($isFolder || $entry->isFile())) {
                $entries[] = ['folder' => $parent, 'entry' => $entry, 'isFolder' => $isFolder];
            } else {
                --$total;
            }
        }

        return new FileSearchResult($entries, $total, $incomplete);
    }

    /**
     * Finds the ones of some files and folders that are there, below a folder and, with a text, match it as in search().
     * No folder is read: only the entries returned, and the ones that are gone, are looked at.
     *
     * @param string       $folder an existing folder, as FileManagerRoot::folder() gives it
     * @param list<string> $paths  as FileManagerRoot::path() gives them
     *
     * @throws FileManagerException 400 when the text cannot be searched
     */
    public function among(FileManagerRoot $root, string $folder, array $paths, ?string $text): FileSearchResult
    {
        $words = $text === null ? [] : self::words($text);
        $start = implode(' ', $words);
        $deadline = $this->time() + $this->maxSeconds;

        $found = [];
        foreach ($paths as $path) {
            if (!str_starts_with($path, rtrim($folder, '/') . '/')) {
                continue;
            }
            $names = explode('/', $path);
            $folded = (string) self::fold(array_pop($names));
            $missing = $missingInName = self::missing($words, $folded);
            if ($words !== [] && count($missingInName) === count($words)) {
                continue;
            }
            foreach ($names as $name) {
                $missing = self::missing($missing, self::fold($name));
            }
            if ($missing === []) {
                $found[] = [
                    'path' => $path,
                    'folder' => implode('/', $names) ?: '/',
                    'rank' => self::rank($folded, $start, $missingInName),
                    'depth' => count($names),
                ];
            }
        }

        $entries = [];
        $gone = 0;
        $incomplete = false;
        foreach (self::sorted($found) as ['path' => $path, 'folder' => $parent]) {
            if (count($entries) === $this->maxResults) {
                break;
            }
            if ($this->time() >= $deadline) {
                $incomplete = true;
                break;
            }
            $entry = new \SplFileInfo($root->absolute($path));
            try {
                // A folder above may have become a link that leads outside
                $root->path($path);
                $isShown = $root->shows($entry) && ($entry->isDir() || $entry->isFile());
            } catch (FileManagerException) {
                $isShown = false;
            }
            if ($isShown) {
                $entries[] = ['folder' => $parent, 'entry' => $entry, 'isFolder' => $entry->isDir()];
            } else {
                ++$gone;
            }
        }

        return new FileSearchResult($entries, count($found) - $gone, $incomplete, $gone);
    }

    /**
     * @return list<string> the words of the text, folded
     *
     * @throws FileManagerException
     */
    private static function words(string $text): array
    {
        $folded = self::fold($text);
        if ($folded === null) {
            throw FileManagerException::badRequest('The text to search is not valid.');
        }
        if (mb_strlen($folded) > self::MAX_LENGTH) {
            throw FileManagerException::badRequest(sprintf('The text to search is too long: at most %d characters.', self::MAX_LENGTH));
        }
        $words = preg_split('/\s+/u', $folded, flags: PREG_SPLIT_NO_EMPTY) ?: [];
        if (mb_strlen(implode('', $words)) < self::MIN_LENGTH) {
            throw FileManagerException::badRequest(sprintf('Type at least %d characters to search.', self::MIN_LENGTH));
        }

        return $words;
    }

    /**
     * The words that are not in a name.
     *
     * @param list<string> $words
     * @param ?string      $name  folded; null has none of them
     *
     * @return list<string>
     */
    private static function missing(array $words, ?string $name): array
    {
        if ($words === [] || $name === null) {
            return $words;
        }

        return array_values(array_filter($words, static fn (string $word): bool => !str_contains($name, $word)));
    }

    /**
     * Without case and accents: "CITTÀ" and "citta" are the same, however the accent is written.
     *
     * @return ?string null when the text is not UTF-8 (a file name can be anything)
     */
    private static function fold(string $text): ?string
    {
        if (preg_match('/[\x80-\xff]/', $text) !== 1) {
            return strtolower($text);
        }
        $decomposed = \Normalizer::normalize($text, \Normalizer::FORM_D);
        if ($decomposed === false) {
            return null;
        }

        // Only the accents of the Latin, Greek and Cyrillic letters: the marks of the Japanese ones make other letters
        $plain = (string) \Normalizer::normalize((string) preg_replace('/[\x{0300}-\x{036F}]+/u', '', $decomposed), \Normalizer::FORM_C);

        // Not mb_strtolower(): a capital sigma would become one letter or another depending on what follows it
        return mb_convert_case($plain, MB_CASE_FOLD, 'UTF-8');
    }

    /**
     * @return iterable<int, \RecursiveDirectoryIterator> the entries of a folder, none when it cannot be read
     */
    private static function entries(string $folder): iterable
    {
        try {
            $iterator = new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_SELF);
        } catch (\UnexpectedValueException) {
            return;
        }
        $index = 0;
        foreach ($iterator as $entry) {
            yield $index++ => $entry;
        }
    }

    /**
     * @param string       $name          folded
     * @param string       $start         the words of the text, folded
     * @param list<string> $missingInName the ones that only the folders above have
     */
    private static function rank(string $name, string $start, array $missingInName): int
    {
        return match (true) {
            str_starts_with($name, $start) => 0,
            $missingInName === [] => 1,
            default => 2,
        };
    }

    /**
     * The names that start with the text first, then the others that have every word, then the ones that need the folders
     * above; among equals the ones in fewer folders, then in natural order.
     *
     * @template T of array{path: string, rank: int, depth: int}
     *
     * @param list<T> $found
     *
     * @return list<T>
     */
    private static function sorted(array $found): array
    {
        usort($found, static fn (array $a, array $b): int => [$a['rank'], $a['depth']] <=> [$b['rank'], $b['depth']]
            ?: strnatcasecmp($a['path'], $b['path']));

        return $found;
    }

    private function time(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
