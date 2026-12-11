<?php

namespace App\AnimeBundle\Model\Tracker;

/**
 * An anime as a tracker API describes it, with its format normalized across trackers.
 */
readonly class TrackerAnimeNode
{
    /** Formats that count as a series when looking for season 1 */
    public const string FORMAT_TV = 'tv';
    public const string FORMAT_TV_SHORT = 'tv_short';
    public const string FORMAT_ONA = 'ona';

    /**
     * @param string|null $format lowercase: tv, tv_short, ona, ova, movie, special, music, … (null when unknown)
     * @param string|null $startDate "YYYY-MM-DD", "YYYY-MM" or "YYYY" (null when unknown)
     */
    public function __construct(
        private int     $id,
        private string  $title,
        private ?string $format,
        private ?string $startDate,
        private string  $url,
    ) {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getFormat(): ?string
    {
        return $this->format;
    }

    public function getStartDate(): ?string
    {
        return $this->startDate;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    public function isTv(): bool
    {
        return $this->format === self::FORMAT_TV || $this->format === self::FORMAT_TV_SHORT;
    }

    public function isOna(): bool
    {
        return $this->format === self::FORMAT_ONA;
    }

    /**
     * @return array{id: int, title: string, format: ?string, start_date: ?string, url: string}
     */
    public function toArray(): array
    {
        return ['id' => $this->id, 'title' => $this->title, 'format' => $this->format, 'start_date' => $this->startDate, 'url' => $this->url];
    }
}
