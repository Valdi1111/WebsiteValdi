<?php

namespace App\AnimeBundle\Service;

use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Exception\TrackerApiException;
use App\AnimeBundle\Exception\UnsupportedTrackerException;
use App\AnimeBundle\Model\Tracker\SeasonOneSuggestion;
use App\AnimeBundle\Model\Tracker\TrackerAnimeEntry;
use App\AnimeBundle\Model\Tracker\TrackerAnimeNode;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Filesystem\Path;

/**
 * Finds season 1 of a series, whose title goes in the ".plexmatch" of the series folder
 * (see the bundle README, ".plexmatch").
 *
 * In order:
 * 1. the anime the user already associated with "Stagione 1" (or "Stagione 01") of the same series folder with
 *    offset 0 or less: the user's own mapping wins (an ONA mapped as season 1 counts, a "real" ONA mapped in
 *    Stagione 0 does not; a part 2 mapped in Stagione 1 with offset 12 does not either);
 * 2. otherwise the oldest TV series (TV or TV short) reached following prequels and parents on the tracker: a
 *    movie can be the only prequel of season 2 (Made in Abyss), and specials hang from their parent;
 * 3. otherwise the oldest ONA (series born as ONAs, e.g. on Netflix).
 *
 * The title comes from the cached list (list_anime) when season 1 is in it, else from the tracker API. Tracker calls
 * are network calls: never call this holding the library guard.
 */
readonly class SeasonOneResolver
{
    /** Safety bound of the walk */
    public const int MAX_NODES = 25;

    /** How long a walk is kept (the relations of an anime rarely change); walks with an error are not kept */
    public const int CACHE_SECONDS = 86400;

    public function __construct(
        private AnimeTrackerLocator    $trackers,
        private SeasonFolderRepository $seasonFolders,
        private ListAnimeRepository    $listAnime,
        private CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * @param string $folder the season folder ("/Show/Stagione 2"): its parent is the series folder
     */
    public function resolve(string $tracker, int $id, string $folder): SeasonOneSuggestion
    {
        $chosenId = $this->associatedSeasonOne($tracker, Path::getDirectory($folder));
        $source = $chosenId !== null ? SeasonOneSuggestion::SOURCE_ASSOCIATION : SeasonOneSuggestion::SOURCE_NONE;

        [$chain, $error] = $this->chain($tracker, $id);

        if ($chosenId === null) {
            $chosenId = $this->oldest(array_filter($chain, static fn(TrackerAnimeNode $n) => $n->isTv()))
                ?? $this->oldest(array_filter($chain, static fn(TrackerAnimeNode $n) => $n->isOna()));
            $source = $chosenId !== null ? SeasonOneSuggestion::SOURCE_CHAIN : SeasonOneSuggestion::SOURCE_NONE;
        }

        return new SeasonOneSuggestion($tracker, array_values($chain), $chosenId, $chosenId !== null ? $this->title($tracker, $chosenId, $chain) : null, $source, $error);
    }

    /**
     * The anime and everything reached on the tracker through prequel and parent relations, cached for a day (a walk
     * with an error is not kept). Only earlier parts are reached: a sequel is never in the chain.
     *
     * Tracker calls are network calls: never call this holding the library guard.
     *
     * @return array{0: array<int, TrackerAnimeNode>, 1: ?string} the nodes by id, and the first error of the walk
     */
    public function chain(string $tracker, int $id): array
    {
        $error = null;
        $item = $this->cache->getItem(sprintf('anime.season_one.%s.%d', preg_replace('/[^a-z0-9_]/i', '_', $tracker), $id));
        if ($item->isHit()) {
            return [$item->get(), null];
        }

        $chain = $this->walk($tracker, $id, $error);
        if ($error === null && $chain !== []) {
            $this->cache->save($item->set($chain)->expiresAfter(self::CACHE_SECONDS));
        }

        return [$chain, $error];
    }

    /**
     * Id of the anime associated with "<series folder>/Stagione 1" (or "Stagione 01") on the same tracker, starting
     * from episode 1 (offset 0 or less).
     */
    private function associatedSeasonOne(string $tracker, string $seriesFolder): ?int
    {
        if ($seriesFolder === '' || $seriesFolder === '/') {
            return null;
        }
        foreach (['Stagione 1', 'Stagione 01'] as $name) {
            $folder = Path::join($seriesFolder, $name);
            // The collation ignores case, the filesystem does not. Several parts can share "Stagione 1" (part 2 with
            // offset 12): only a part that starts from episode 1 (offset 0 or less) is season 1. A folder holding
            // only later parts (season 1 itself was never associated) says nothing: the tracker chain decides
            $associations = array_values(array_filter(
                // Only the series library has season folders: a film folder is never a season 1
                $this->seasonFolders->findBy(['tracker' => $tracker, 'library' => Library::series, 'folder' => $folder]),
                static fn(SeasonFolder $association): bool => $association->getFolder() === $folder
                    && (int) $association->getEpisodeOffset() <= 0,
            ));
            if ($associations !== []) {
                // The lowest offset, then the lowest id, so that the answer never depends on the query order
                usort($associations, static fn(SeasonFolder $a, SeasonFolder $b): int => [(int) $a->getEpisodeOffset(), $a->getId()] <=> [(int) $b->getEpisodeOffset(), $b->getId()]);

                return $associations[0]->getId();
            }
        }

        return null;
    }

    /**
     * The anime and everything reached through prequel and parent relations. An anime that cannot be read is
     * skipped (the first error is reported in $error): the rest of the chain is still useful.
     *
     * @return array<int, TrackerAnimeNode> by id
     */
    private function walk(string $tracker, int $id, ?string &$error): array
    {
        try {
            $service = $this->trackers->get($tracker);
        } catch (UnsupportedTrackerException $e) {
            $error = $e->getMessage();
            return [];
        }

        $nodes = [];
        $queue = [$id];
        $queued = [$id => true];

        while ($queue !== [] && count($nodes) < self::MAX_NODES) {
            try {
                $entry = $service->fetchAnimeEntry(array_shift($queue));
            } catch (TrackerApiException $e) {
                $error ??= $e->getMessage();
                continue;
            }
            $nodes[$entry->getNode()->getId()] = $entry->getNode();

            foreach ($entry->getRelations() as $relation) {
                $next = $relation['node']->getId();
                if (isset($queued[$next]) || !in_array($relation['type'], [TrackerAnimeEntry::RELATION_PREQUEL, TrackerAnimeEntry::RELATION_PARENT], true)) {
                    continue;
                }
                $queued[$next] = true;
                $queue[] = $next;
            }
        }

        return $nodes;
    }

    /**
     * @param array<int, TrackerAnimeNode> $nodes
     */
    private function oldest(array $nodes): ?int
    {
        // Unknown dates last, then by id
        usort($nodes, static fn(TrackerAnimeNode $a, TrackerAnimeNode $b): int =>
            [$a->getStartDate() === null, $a->getStartDate(), $a->getId()] <=> [$b->getStartDate() === null, $b->getStartDate(), $b->getId()]);

        return ($nodes[0] ?? null)?->getId();
    }

    /**
     * @param array<int, TrackerAnimeNode> $chain
     */
    private function title(string $tracker, int $id, array $chain): ?string
    {
        $cached = $this->listAnime->findOneBy(['id' => $id, 'tracker' => $tracker]);
        if ($cached?->getTitle()) {
            return $cached->getTitle();
        }
        if (isset($chain[$id])) {
            return $chain[$id]->getTitle();
        }
        try {
            return $this->trackers->get($tracker)->fetchAnimeEntry($id)->getNode()->getTitle();
        } catch (TrackerApiException) {
            return null;
        }
    }
}
