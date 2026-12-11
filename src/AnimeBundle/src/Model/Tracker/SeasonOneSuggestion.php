<?php

namespace App\AnimeBundle\Model\Tracker;

/**
 * Season 1 of a series, as suggested for its ".plexmatch" (see SeasonOneResolver).
 */
readonly class SeasonOneSuggestion
{
    /** Found through the user's own "Stagione 1" season folder */
    public const string SOURCE_ASSOCIATION = 'association';
    /** Chosen in the prequel chain of the tracker */
    public const string SOURCE_CHAIN = 'chain';
    /** Nothing found: the user writes the title */
    public const string SOURCE_NONE = 'none';

    /**
     * @param list<TrackerAnimeNode> $chain the anime and every prequel/parent reached
     */
    public function __construct(
        private string  $tracker,
        private array   $chain,
        private ?int    $chosenId,
        private ?string $title,
        private string  $source,
        private ?string $error = null,
    ) {
    }

    public function getTracker(): string
    {
        return $this->tracker;
    }

    /**
     * @return list<TrackerAnimeNode>
     */
    public function getChain(): array
    {
        return $this->chain;
    }

    public function getChosenId(): ?int
    {
        return $this->chosenId;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'tracker' => $this->tracker,
            'chain' => array_map(static fn(TrackerAnimeNode $node) => $node->toArray(), $this->chain),
            'chosen_id' => $this->chosenId,
            'title' => $this->title,
            'source' => $this->source,
            'error' => $this->error,
        ];
    }
}
