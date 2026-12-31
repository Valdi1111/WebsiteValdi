<?php

namespace App\MangaBundle\Repository;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Metadata\MetadataFilter;
use App\MangaBundle\Entity\Library;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Entity\SeriesMetadata;
use App\MangaBundle\Model\Api\SeriesListQuery;
use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Model\SeriesListFilter;
use App\MangaBundle\Model\SeriesListSort;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Series>
 *
 * @method Series|null find($id, $lockMode = null, $lockVersion = null)
 * @method Series|null findOneBy(array $criteria, array $orderBy = null)
 * @method Series[]    findAll()
 * @method Series[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class SeriesRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Series::class);
    }

    /**
     * One page of the list of a library, without the ignored series.
     *
     * @return array{series: Series[], series_count: int, total_count: int, missing_count: int, translation_groups: list<string>, metadata_values: array<string, list<string|bool>>}
     *         `series_count` counts the series that match, `total_count` all of them, `missing_count` the ones of
     *         SeriesListFilter::Missing. The missing series are in the list, so they are counted here. The groups and the
     *         values of the metadata (MetadataFilter::values()) are the ones of the whole library
     */
    public function search(Library $library, User $user, SeriesListQuery $query, MetadataFilter $metadata = new MetadataFilter()): array
    {
        $all = $this->createQueryBuilder('s')
            ->andWhere('s.library = :library')
            ->andWhere('s.state <> :ignored')
            ->setParameter('library', $library)
            ->setParameter('ignored', DiskState::Ignored);
        $filtered = (clone $all)->leftJoin(SeriesMetadata::class, 'm', Join::ON, 'm.series = s');
        foreach ($query->terms() as $i => $term) {
            // The path and the JSON of the authors tell upper and lower case apart
            $filtered->andWhere("(s.title LIKE :term$i OR LOWER(s.path) LIKE LOWER(:term$i) OR LOWER(m.authors) LIKE LOWER(:author$i))")
                ->setParameter("term$i", '%' . addcslashes($term, '%_\\') . '%')
                ->setParameter("author$i", MetadataFilter::contains($term));
        }
        if ($query->filter !== null) {
            self::filter($filtered, $query->filter, $user);
        }
        if ($query->group !== null) {
            $filtered->andWhere('s.translationGroup = :group')
                ->setParameter('group', $query->group);
        }
        if ($query->type !== null) {
            $filtered->andWhere('m.type = :type')
                ->setParameter('type', $query->type);
        }
        $metadata->apply($filtered, 'm');

        $page = (clone $filtered)
            ->setFirstResult($query->offset)
            ->setMaxResults($query->limit);
        $direction = $query->direction();
        match ($query->sort) {
            // The missing parts count too: a series that is gone keeps its place in the list
            SeriesListSort::Recent => $page
                ->leftJoin(Part::class, 'p', Join::ON, 'p.series = s AND p.state <> :ignored')
                ->leftJoin(Progress::class, 'pr', Join::ON, 'pr.part = p AND pr.user = :user')
                ->addSelect('COALESCE(MAX(pr.lastRead), s.created) AS HIDDEN sortRecent')
                ->setParameter('user', $user)
                ->groupBy('s')
                ->addOrderBy('sortRecent', $direction),
            SeriesListSort::Updated => $page->addOrderBy('s.updated', $direction),
            SeriesListSort::Title => $page->addOrderBy('s.title', $direction),
        };
        $page->addOrderBy('s.id', $direction);
        $missing = clone $all;
        self::filter($missing, SeriesListFilter::Missing, $user);

        return [
            'series' => $page->getQuery()->getResult(),
            'series_count' => $this->countSeries($filtered),
            'total_count' => $this->countSeries($all),
            'missing_count' => $this->countSeries($missing),
            'translation_groups' => $this->findTranslationGroups($library),
            'metadata_values' => $this->findMetadataValues($library),
        ];
    }

    /**
     * @return array<string, list<string|bool>> MetadataFilter::values() of the series of a library, without the ignored ones
     */
    private function findMetadataValues(Library $library): array
    {
        return MetadataFilter::values($this->createQueryBuilder('s')
            ->select('m.genres', 'm.authors', 'm.status', 'm.contentRating', 'm.licensed', 'm.type')
            ->innerJoin(SeriesMetadata::class, 'm', Join::ON, 'm.series = s')
            ->andWhere('s.library = :library')
            ->andWhere('s.state <> :ignored')
            ->setParameter('library', $library)
            ->setParameter('ignored', DiskState::Ignored)
            ->getQuery()
            ->getArrayResult());
    }

    private static function filter(QueryBuilder $qb, SeriesListFilter $filter, User $user): void
    {
        if ($filter === SeriesListFilter::Missing) {
            $qb->andWhere(sprintf('(s.state = :missing OR EXISTS (SELECT mp.id FROM %s mp WHERE mp.series = s AND mp.state = :missing))', Part::class))
                ->setParameter('missing', DiskState::Missing);

            return;
        }

        $begun = sprintf('EXISTS (SELECT bp.id FROM %s bp INNER JOIN %s bpr ON bpr.part = bp AND bpr.user = :user WHERE bp.series = s AND bp.state = :present)', Part::class, Progress::class);
        $left = sprintf('EXISTS (SELECT lp.id FROM %s lp LEFT JOIN %s lpr ON lpr.part = lp AND lpr.user = :user AND lpr.finished = :finished WHERE lp.series = s AND lp.state = :present AND lp.counted = :counted AND lpr.part IS NULL)', Part::class, Progress::class);
        $qb->andWhere('s.state = :present')
            ->andWhere($filter === SeriesListFilter::Unread ? 'NOT ' . $begun : $begun)
            ->setParameter('present', DiskState::Present)
            ->setParameter('user', $user);
        if ($filter !== SeriesListFilter::Unread) {
            $qb->andWhere($filter === SeriesListFilter::Reading ? $left : 'NOT ' . $left)
                ->setParameter('finished', true)
                ->setParameter('counted', true);
        }
    }

    private function countSeries(QueryBuilder $qb): int
    {
        return (int) (clone $qb)->select('COUNT(s.id)')->getQuery()->getSingleScalarResult();
    }

    /**
     * Every series of a library, also the missing and the ignored ones.
     *
     * @return list<int>
     */
    public function findIdsByLibrary(Library $library): array
    {
        return $this->createQueryBuilder('s')
            ->select('s.id')
            ->andWhere('s.library = :library')
            ->setParameter('library', $library)
            ->getQuery()
            ->getSingleColumnResult();
    }

    /**
     * The ones of these series that are in a library, without the ignored ones.
     *
     * @param list<int> $ids
     *
     * @return list<Series>
     */
    public function findInLibrary(Library $library, array $ids): array
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.id IN (:ids)')
            ->andWhere('s.library = :library')
            ->andWhere('s.state <> :ignored')
            ->setParameter('ids', $ids)
            ->setParameter('library', $library)
            ->setParameter('ignored', DiskState::Ignored)
            ->getQuery()
            ->getResult();
    }

    /**
     * The series of every library by title, without the missing ones.
     *
     * @return list<Series>
     */
    public function findInLibraries(): array
    {
        return $this->createQueryBuilder('s')
            ->addSelect('l')
            ->innerJoin('s.library', 'l')
            ->andWhere('s.state = :present')
            ->setParameter('present', DiskState::Present)
            ->addOrderBy('s.title', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * The translation groups written so far, by name.
     *
     * @param ?Library $library only the ones of its series, without the ignored ones; null for every library
     *
     * @return list<string>
     */
    public function findTranslationGroups(?Library $library = null): array
    {
        $qb = $this->createQueryBuilder('s')
            ->select('s.translationGroup')
            ->distinct()
            ->andWhere('s.translationGroup IS NOT NULL')
            ->addOrderBy('s.translationGroup', \SortDirection::Ascending);
        if ($library !== null) {
            $qb->andWhere('s.library = :library')
                ->andWhere('s.state <> :ignored')
                ->setParameter('library', $library)
                ->setParameter('ignored', DiskState::Ignored);
        }

        return $qb->getQuery()->getSingleColumnResult();
    }

    /**
     * The series of every library with numbered volumes, without the missing ones. The ones whose releases were read
     * longest ago come first: a check that stops halfway leaves the others for the next one.
     *
     * @return list<int>
     */
    public function findIdsWithVolumes(): array
    {
        $qb = $this->createQueryBuilder('s')
            ->select('s.id')
            ->andWhere('s.state = :present')
            ->andWhere(sprintf('EXISTS (SELECT p.id FROM %s p WHERE p.series = s AND p.state = :present AND p.kind = :volume AND p.number IS NOT NULL)', Part::class))
            ->setParameter('present', DiskState::Present)
            ->setParameter('volume', PartKind::Volume)
            ->addOrderBy('s.releasesChecked', \SortDirection::Ascending)
            ->addOrderBy('s.title', \SortDirection::Ascending);

        return array_column($qb->getQuery()->getArrayResult(), 'id');
    }

    /**
     * The volumes of each series, also the missing and the ignored ones, by the id of the series.
     *
     * @param list<int> $ids
     *
     * @return array<int, list<array{number: ?float, state: DiskState, path: string, type: PartType}>>
     */
    public function volumes(array $ids): array
    {
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(p.series) AS series', 'p.number', 'p.state', 'p.path', 'p.type')
            ->from(Part::class, 'p')
            ->andWhere('p.series IN (:series)')
            ->andWhere('p.kind = :volume')
            ->setParameter('series', $ids)
            ->setParameter('volume', PartKind::Volume)
            ->getQuery()
            ->getArrayResult();
        $volumes = [];
        foreach ($rows as ['series' => $series, 'number' => $number, 'state' => $state, 'path' => $path, 'type' => $type]) {
            $volumes[$series][] = ['number' => $number, 'state' => $state, 'path' => $path, 'type' => $type];
        }

        return $volumes;
    }

    /**
     * How many parts each series has, and how many the user read, by the id of the series. The missing parts are only in
     * `missing`, and in `lastRead`: the user did read them. The ones an admin took out of the counts are only in these two.
     *
     * @param list<int> $ids
     *
     * @return array<int, array{series: int, parts: int, volumes: int, finished: int, missing: int, lastRead: ?string}>
     */
    public function statistics(User $user, array $ids): array
    {
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select(
                'IDENTITY(p.series) AS series',
                'SUM(CASE WHEN p.state = :present AND p.counted = :counted THEN 1 ELSE 0 END) AS parts',
                'SUM(CASE WHEN p.state = :present AND p.counted = :counted AND p.kind = :volume THEN 1 ELSE 0 END) AS volumes',
                'SUM(CASE WHEN p.state = :present AND p.counted = :counted AND pr.finished = :finished THEN 1 ELSE 0 END) AS finished',
                'SUM(CASE WHEN p.state = :missing THEN 1 ELSE 0 END) AS missing',
                'MAX(pr.lastRead) AS lastRead',
            )
            ->from(Part::class, 'p')
            ->leftJoin(Progress::class, 'pr', Join::ON, 'pr.part = p AND pr.user = :user')
            ->andWhere('p.series IN (:series)')
            ->andWhere('p.state <> :ignored')
            ->groupBy('p.series')
            ->setParameter('volume', PartKind::Volume)
            ->setParameter('counted', true)
            ->setParameter('finished', true)
            ->setParameter('present', DiskState::Present)
            ->setParameter('missing', DiskState::Missing)
            ->setParameter('ignored', DiskState::Ignored)
            ->setParameter('user', $user)
            ->setParameter('series', $ids)
            ->getQuery()
            ->getArrayResult();

        return array_column($rows, null, 'series');
    }

    /**
     * The series the user has begun, in every library, that still have a part to read, among the ones that count: the ones
     * read last first.
     *
     * @return list<int>
     */
    public function findIdsToContinue(User $user, int $limit): array
    {
        $left = $this->getEntityManager()->createQueryBuilder()
            ->select('o.id')
            ->from(Part::class, 'o')
            ->leftJoin(Progress::class, 'op', Join::ON, 'op.part = o AND op.user = :user AND op.finished = :finished')
            ->andWhere('o.series = s')
            ->andWhere('o.state = :present')
            ->andWhere('o.counted = :counted')
            ->andWhere('o.error IS NULL')
            ->andWhere('op.part IS NULL');

        $rows = $this->createQueryBuilder('s')
            ->select('s.id')
            ->addSelect('MAX(pr.lastRead) AS HIDDEN lastRead')
            ->innerJoin(Part::class, 'p', Join::ON, 'p.series = s AND p.state = :present')
            ->innerJoin(Progress::class, 'pr', Join::ON, 'pr.part = p AND pr.user = :user')
            ->andWhere('s.state = :present')
            ->groupBy('s.id')
            // Not in WHERE, where it would be worked out for each part the user read
            ->having(sprintf('EXISTS (%s)', $left->getDQL()))
            ->setParameter('user', $user)
            ->setParameter('present', DiskState::Present)
            ->setParameter('finished', true)
            ->setParameter('counted', true)
            ->addOrderBy('lastRead', \SortDirection::Descending)
            ->addOrderBy('s.id', \SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        return array_column($rows, 'id');
    }
}
