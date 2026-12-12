<?php

namespace App\AnimeBundle\Model\Library;

/**
 * Result of the library check: the series that are not aligned with the files on disk, and what was read.
 */
readonly class LibraryCheckReport
{
    /**
     * @param list<LibraryCheckSeries> $series the reported series (with an issue or a note), sorted by title
     * @param list<Library> $libraries the libraries read (the films one only when it is configured)
     */
    public function __construct(
        public LibraryCheckStatus $status,
        public ?string            $message,
        public \DateTimeImmutable $checkedAt,
        public int                $durationMs,
        public int                $folders = 0,
        public int                $files = 0,
        public int                $unownedVideos = 0,
        public int                $downloads = 0,
        public int                $seriesTotal = 0,
        public array              $series = [],
        public array              $libraries = [Library::series],
    ) {
    }

    /**
     * Number of downloads per class.
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        $counts = array_fill_keys(array_map(static fn(LibraryIssueClass $class): string => $class->value, LibraryIssueClass::cases()), 0);
        foreach ($this->series as $series) {
            foreach ($series->entriesWithIssues() as $entry) {
                foreach ($entry->classes() as $class) {
                    $counts[$class->value]++;
                }
            }
        }

        return $counts;
    }

    /**
     * Whether some download has a problem (notes and downloads marked as removed do not count).
     */
    public function hasIssues(): bool
    {
        foreach ($this->counts() as $class => $count) {
            if ($count > 0 && LibraryIssueClass::from($class)->isProblem()) {
                return true;
            }
        }

        return false;
    }

    public function toArray(): array
    {
        return [
            'status' => $this->status->value,
            'message' => $this->message,
            'checked_at' => $this->checkedAt->format(\DATE_ATOM),
            'duration_ms' => $this->durationMs,
            'library' => ['folders' => $this->folders, 'files' => $this->files, 'unowned_videos' => $this->unownedVideos],
            'libraries' => array_map(static fn(Library $library): string => $library->value, $this->libraries),
            'downloads' => $this->downloads,
            'series_total' => $this->seriesTotal,
            'counts' => $this->counts(),
            'series' => array_map(static fn(LibraryCheckSeries $series): array => $series->toArray(), $this->series),
        ];
    }
}
