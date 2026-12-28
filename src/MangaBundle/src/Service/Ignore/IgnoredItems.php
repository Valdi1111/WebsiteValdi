<?php

namespace App\MangaBundle\Service\Ignore;

use App\MangaBundle\Entity\Library;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\Ignore\IgnoreMatch;
use App\MangaBundle\Model\Ignore\IgnoreRules;
use App\MangaBundle\Model\NaturalOrder;
use App\MangaBundle\Service\MangaFolder;
use App\MangaBundle\Service\PartFinder;

/**
 * What the .mangaignore files of a library ignore, read from the disk: the site may never have seen it. What is inside an
 * ignored folder is not listed.
 *
 * @phpstan-type Item array{path: string, name: string, rule: ?string, file: string}
 */
class IgnoredItems
{
    public function __construct(
        private readonly MangaFolder $folder,
        private readonly PartFinder  $finder,
    ) {
    }

    /**
     * The folders of the series that are ignored.
     *
     * @return list<Item>
     *
     * @throws MangaException
     */
    public function ofLibrary(Library $library): array
    {
        clearstatcache(true);
        $root = $this->folder->getRoot($library);
        $rules = IgnoreRules::of($root);
        $ignored = [];
        foreach ($this->folder->listSeries($library) as $name) {
            $match = $rules->enter($name);
            if ($match instanceof IgnoreMatch) {
                $ignored[$name] = $match;
            }
        }

        return self::items($ignored);
    }

    /**
     * The files and the folders that are ignored inside a series. Nothing when the series itself is.
     *
     * @return list<Item>
     *
     * @throws MangaException
     */
    public function ofSeries(Series $series): array
    {
        clearstatcache(true);
        $root = $this->folder->getRoot($series->getLibrary());
        $rules = IgnoreRules::of($root)->enter($series->getPath());
        if ($rules instanceof IgnoreMatch || !MangaFolder::contains($root, $series->getPath())) {
            return [];
        }
        $ignored = [];
        try {
            $this->finder->find($root . '/' . $series->getPath(), $rules, $ignored);
        } catch (\RuntimeException $e) {
            throw $e instanceof MangaException ? $e : MangaException::unreadable('A folder or a file of the series cannot be read.', $e);
        }

        return self::items($ignored, $series->getPath() . '/');
    }

    /**
     * @param array<string, IgnoreMatch> $ignored by path
     *
     * @return list<Item>
     */
    private static function items(array $ignored, string $prefix = ''): array
    {
        $items = [];
        foreach ($ignored as $path => $match) {
            // A name on the disk may not be valid UTF-8, which JSON refuses. No part has such a name
            if (mb_check_encoding((string) $path, 'UTF-8') && mb_check_encoding((string) $match->rule, 'UTF-8')) {
                $items[] = ['path' => $prefix . $path, 'name' => basename((string) $path), 'rule' => $match->rule, 'file' => $match->file];
            }
        }

        return NaturalOrder::sort($items, static fn (array $item): string => $item['path']);
    }
}
