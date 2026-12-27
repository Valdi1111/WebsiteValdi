<?php

namespace App\AnimeBundle\Repository;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Entity\EpisodeDownloadAttempt;
use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Model\Library\LibraryRecord;
use App\CoreBundle\Model\StandardTable\TableRepositoryInterface;
use App\CoreBundle\Model\StandardTable\TableRepositoryTrait;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<EpisodeDownload>
 *
 * @method EpisodeDownload|null find($id, $lockMode = null, $lockVersion = null)
 * @method EpisodeDownload|null findOneBy(array $criteria, array $orderBy = null)
 * @method EpisodeDownload[]    findAll()
 * @method EpisodeDownload[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class EpisodeDownloadRepository extends ServiceEntityRepository implements TableRepositoryInterface
{
    use TableRepositoryTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EpisodeDownload::class);
    }

    /**
     * Downloads of a series: the ones whose trigger tracker is $tracker/$trackerId, any provider and state.
     *
     * @return EpisodeDownload[] ordered by id
     */
    public function findSeriesDownloads(string $tracker, int $trackerId): array
    {
        return $this->createQueryBuilder('e')
            ->innerJoin('e.trackers', 't', 'WITH', 't.isTrigger = true')
            ->andWhere('t.tracker = :tracker')
            ->andWhere('t.trackerId = :trackerId')
            ->setParameter('tracker', $tracker)
            ->setParameter('trackerId', $trackerId)
            ->orderBy('e.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * How many downloads of an anime are in each state, in one aggregate query.
     *
     * @param bool $triggerOnly true: only the downloads whose trigger tracker is the anime (the ones its season folder
     *                          applies to); false: every download with a tracker row for it
     * @return array<string, int> by state value, only the states that have downloads
     */
    public function countSeriesDownloadsByState(string $tracker, int $trackerId, bool $triggerOnly): array
    {
        $rows = $this->seriesQuery($tracker, $trackerId, $triggerOnly)
            ->select('e.state AS state, COUNT(DISTINCT e.id) AS total')
            ->groupBy('e.state')
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $state = $row['state'] instanceof EpisodeDownloadState ? $row['state']->value : (string) $row['state'];
            $counts[$state] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * The latest downloads of an anime (highest id first), as plain rows: no entity is loaded.
     *
     * @param bool $triggerOnly see countSeriesDownloadsByState()
     * @return list<array{id: int, provider: string, episode: ?string, state: EpisodeDownloadState|string, folder: ?string, file: ?string, created: ?\DateTimeInterface, completed: ?\DateTimeInterface, removed_at: ?\DateTimeInterface}>
     */
    public function findRecentSeriesDownloads(string $tracker, int $trackerId, bool $triggerOnly, int $limit): array
    {
        return $this->seriesQuery($tracker, $trackerId, $triggerOnly)
            ->select('DISTINCT e.id, e.provider, e.episode, e.state, e.folder, e.file, e.created, e.completed, e.removedAt AS removed_at')
            ->orderBy('e.id', \SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();
    }

    private function seriesQuery(string $tracker, int $trackerId, bool $triggerOnly): QueryBuilder
    {
        $qb = $this->createQueryBuilder('e');
        if ($triggerOnly) {
            $qb->innerJoin('e.trackers', 't', 'WITH', 't.isTrigger = true');
        } else {
            $qb->innerJoin('e.trackers', 't');
        }

        return $qb
            ->andWhere('t.tracker = :tracker')
            ->andWhere('t.trackerId = :trackerId')
            ->setParameter('tracker', $tracker)
            ->setParameter('trackerId', $trackerId);
    }

    /**
     * Downloads of one provider episode page (used for downloads without a trigger tracker).
     *
     * @return EpisodeDownload[] ordered by id
     */
    public function findByProviderAndEpisodeUrl(string $provider, string $episodeUrl): array
    {
        return $this->findBy(['provider' => $provider, 'episodeUrl' => $episodeUrl], ['id' => 'ASC']);
    }

    /**
     * Downloads whose file is exactly $folder/$file of $library.
     *
     * The columns use a case-insensitive collation while the library filesystem is case-sensitive,
     * so the SQL match is narrowed to an exact, byte-for-byte comparison in PHP.
     *
     * @return EpisodeDownload[] ordered by id
     */
    public function findByFolderAndFile(Library $library, string $folder, string $file): array
    {
        $candidates = $this->findBy(['library' => $library, 'folder' => $folder, 'file' => $file], ['id' => 'ASC']);

        return array_values(array_filter(
            $candidates,
            static fn(EpisodeDownload $download): bool => $download->getFolder() === $folder && $download->getFile() === $file,
        ));
    }

    /**
     * Downloads whose folder is exactly $folder of $library (byte for byte, see findByFolderAndFile()), any state.
     *
     * @return EpisodeDownload[] ordered by id
     */
    public function findByFolder(Library $library, string $folder): array
    {
        return array_values(array_filter(
            $this->findBy(['library' => $library, 'folder' => $folder], ['id' => 'ASC']),
            static fn(EpisodeDownload $download): bool => $download->getFolder() === $folder,
        ));
    }

    /**
     * The most recently accepted download of a series, the one that gives its provider (see the bundle README, "One
     * provider per series"): by acceptance time, else creation time (EpisodeDownload::getAcceptanceTime()), then id.
     *
     * @param bool $triggerOnly see countSeriesDownloadsByState()
     */
    public function findLatestAccepted(string $tracker, int $trackerId, bool $triggerOnly = true): ?EpisodeDownload
    {
        return $this->seriesQuery($tracker, $trackerId, $triggerOnly)
            ->addSelect('COALESCE(e.acceptedAt, e.created) AS HIDDEN acceptanceTime')
            ->andWhere('e.state NOT IN (:rejected)')
            ->setParameter('rejected', array_values(array_filter(EpisodeDownloadState::cases(), static fn(EpisodeDownloadState $s): bool => $s->isRejected())))
            ->orderBy('acceptanceTime', \SortDirection::Descending)
            ->addOrderBy('e.id', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Every download with the values the library check needs, in one query: no entity is loaded.
     *
     * @return list<LibraryRecord> ordered by id
     */
    public function findLibraryRecords(): array
    {
        return $this->libraryRecords($this->createQueryBuilder('e'));
    }

    /**
     * The records whose folder is exactly $folder of $library (byte for byte, see findByFolderAndFile()), any state, in
     * one query: no entity is loaded.
     *
     * @return list<LibraryRecord> ordered by id
     */
    public function findFolderRecords(Library $library, string $folder): array
    {
        $records = $this->libraryRecords($this->createQueryBuilder('e')
            ->andWhere('e.library = :library')
            ->andWhere('e.folder = :folder')
            ->setParameter('library', $library)
            ->setParameter('folder', $folder));

        return array_values(array_filter($records, static fn(LibraryRecord $record): bool => $record->folder === $folder));
    }

    /**
     * The records in the season folders of a tracker, all of them in one query: no entity is loaded. The collation
     * ignores case, so a record may be in a folder that differs from the season folder by case: compare them.
     *
     * @return list<LibraryRecord> ordered by id
     */
    public function findSeasonFolderRecords(string $tracker): array
    {
        return $this->libraryRecords($this->createQueryBuilder('e')
            ->andWhere('EXISTS (SELECT s.id FROM ' . SeasonFolder::class . ' s WHERE s.tracker = :tracker AND s.library = e.library AND s.folder = e.folder)')
            ->setParameter('tracker', $tracker));
    }

    /**
     * The records with these download ids: no entity is loaded.
     *
     * @param list<int> $ids
     * @return list<LibraryRecord> ordered by id
     */
    public function findRecords(array $ids): array
    {
        return $this->libraryRecords($this->createQueryBuilder('e')->andWhere('e.id IN (:ids)')->setParameter('ids', $ids));
    }

    /**
     * The download ids of the anime of a tracker, whatever tracker triggered them, in one query.
     *
     * @param ?int $trackerId only the ones of this anime
     * @return array<int, list<int>> by anime id
     */
    public function findIdsByAnime(string $tracker, ?int $trackerId = null): array
    {
        $query = $this->createQueryBuilder('e')
            ->select('DISTINCT e.id, t.trackerId')
            ->innerJoin('e.trackers', 't')
            ->andWhere('t.tracker = :tracker')
            ->setParameter('tracker', $tracker);
        if ($trackerId !== null) {
            $query->andWhere('t.trackerId = :trackerId')->setParameter('trackerId', $trackerId);
        }

        $ids = [];
        foreach ($query->getQuery()->getArrayResult() as $row) {
            $ids[(int) $row['trackerId']][] = (int) $row['id'];
        }

        return $ids;
    }

    /**
     * The downloads of $query (root alias "e") as library records.
     *
     * @return list<LibraryRecord> ordered by id
     */
    private function libraryRecords(QueryBuilder $query): array
    {
        $rows = $query
            ->select('e.id, e.state, e.provider, e.episodeUrl, e.library, e.folder, e.file, e.episode, e.originalEpisode, e.originalFile, e.removedAt, t.tracker, t.trackerId')
            ->addSelect('(SELECT COUNT(a.id) FROM ' . EpisodeDownloadAttempt::class . ' a WHERE a.episodeDownload = e AND a.state = :completed) AS completedAttempts')
            ->leftJoin('e.trackers', 't', 'WITH', 't.isTrigger = true')
            ->setParameter('completed', EpisodeDownloadState::completed)
            ->orderBy('e.id', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        $records = [];
        foreach ($rows as $row) {
            // One record per download, even if a download had two trigger trackers
            $records[$row['id']] ??= new LibraryRecord(
                (int) $row['id'],
                $row['state'] instanceof EpisodeDownloadState ? $row['state'] : EpisodeDownloadState::from((string) $row['state']),
                (string) $row['provider'],
                (string) $row['episodeUrl'],
                $row['folder'],
                $row['file'],
                $row['episode'],
                $row['originalEpisode'],
                $row['originalFile'],
                (int) $row['completedAttempts'] > 0,
                $row['tracker'],
                $row['trackerId'] !== null ? (int) $row['trackerId'] : null,
                $row['removedAt'] instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($row['removedAt']) : null,
                $row['library'] instanceof Library ? $row['library'] : Library::from((string) $row['library']),
            );
        }

        return array_values($records);
    }

}
