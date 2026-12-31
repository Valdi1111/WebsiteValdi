<?php

namespace App\AnimeBundle\Model\Tracker;

/**
 * An anime with the anime it is related to, as a tracker API gives them.
 */
readonly class TrackerAnimeEntry
{
    /** Normalized relation types followed to find season 1 */
    public const string RELATION_PREQUEL = 'prequel';
    public const string RELATION_PARENT = 'parent';
    /** The one that anime:sequels:check reads */
    public const string RELATION_SEQUEL = 'sequel';

    /**
     * @param list<array{type: string, node: TrackerAnimeNode}> $relations type normalized to lowercase
     *        ("prequel", "sequel", "parent", "side_story", "alternative", "other", …)
     */
    public function __construct(
        private TrackerAnimeNode $node,
        private array            $relations,
    ) {
    }

    public function getNode(): TrackerAnimeNode
    {
        return $this->node;
    }

    /**
     * @return list<array{type: string, node: TrackerAnimeNode}>
     */
    public function getRelations(): array
    {
        return $this->relations;
    }
}
