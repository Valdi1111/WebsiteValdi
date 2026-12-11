<?php

namespace App\AnimeBundle\Model;

/**
 * Result of numbering one provider episode with a season offset.
 */
readonly class EpisodeNumbering
{
    /**
     * @param list<int|float> $numbers episode numbers after the offset (integer ranges are expanded, e.g. [19, 20, 21])
     * @param string $episode display string after the offset ("19", "19.5", "19-21")
     * @param string|null $file file name after the offset, null when the provider gave none
     * @param list<EpisodeNumberingWarning> $warnings non-blocking remarks
     */
    public function __construct(
        private array   $numbers,
        private string  $episode,
        private ?string $file,
        private array   $warnings = [],
    ) {
    }

    /**
     * @return list<int|float>
     */
    public function getNumbers(): array
    {
        return $this->numbers;
    }

    public function getEpisode(): string
    {
        return $this->episode;
    }

    public function getFile(): ?string
    {
        return $this->file;
    }

    /**
     * @return list<EpisodeNumberingWarning>
     */
    public function getWarnings(): array
    {
        return $this->warnings;
    }

    public function hasWarning(EpisodeNumberingWarning $warning): bool
    {
        return in_array($warning, $this->warnings, true);
    }
}
