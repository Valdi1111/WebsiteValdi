<?php

namespace App\AnimeBundle\Repository;

use App\AnimeBundle\Entity\ListAnime;
use App\AnimeBundle\Entity\SeasonFolder;
use App\CoreBundle\Model\StandardTable\TableRepositoryInterface;
use App\CoreBundle\Model\StandardTable\TableRepositoryTrait;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ListAnime>
 *
 * @method ListAnime|null find($id, $lockMode = null, $lockVersion = null)
 * @method ListAnime|null findOneBy(array $criteria, array $orderBy = null)
 * @method ListAnime[]    findAll()
 * @method ListAnime[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class ListAnimeRepository extends ServiceEntityRepository implements TableRepositoryInterface
{
    use TableRepositoryTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ListAnime::class);
    }

    /**
     * Titles of every cached anime, keyed "tracker:id" (one query, for the library check).
     *
     * @return array<string, string>
     */
    public function findTitles(): array
    {
        $titles = [];
        foreach ($this->createQueryBuilder('a')->select('a.id, a.tracker, a.title')->getQuery()->getArrayResult() as $row) {
            $titles[$row['tracker'] . ':' . $row['id']] = (string) $row['title'];
        }

        return $titles;
    }

    /**
     * Anime of a tracker's cached list whose title or English title contains $query (case-insensitive, as the column
     * collation), or whose id is $query (listed first), with the folder of their season folder if they have one.
     *
     * @return list<array{id: int, title: string, title_en: string, media_type: string, num_episodes: int, folder: ?string, episode_offset: ?int}>
     */
    public function search(string $tracker, string $query, int $limit = 20): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        $qb = $this->createQueryBuilder('a')
            ->select('a.id, a.title, a.titleEn AS title_en, a.mediaType AS media_type, a.numEpisodes AS num_episodes, s.folder, s.episodeOffset AS episode_offset')
            ->leftJoin(SeasonFolder::class, 's', Join::ON, 's.id = a.id AND s.tracker = a.tracker')
            ->andWhere('a.tracker = :tracker')
            ->setParameter('tracker', $tracker)
            ->orderBy('a.title', \SortDirection::Ascending)
            ->setMaxResults($limit);

        $text = $qb->expr()->orX('a.title LIKE :text', 'a.titleEn LIKE :text');
        $qb->setParameter('text', '%' . addcslashes($query, '%_\\') . '%');
        if (ctype_digit($query)) {
            // The anime with that id first: a short number also matches many titles
            $text->add('a.id = :id');
            $qb->setParameter('id', (int) $query)
                ->addSelect('CASE WHEN a.id = :id THEN 0 ELSE 1 END AS HIDDEN exactId')
                ->orderBy('exactId', \SortDirection::Ascending)
                ->addOrderBy('a.title', \SortDirection::Ascending);
        }
        $qb->andWhere($text);

        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'title_en' => (string) $row['title_en'],
            'media_type' => $row['media_type'] instanceof \BackedEnum ? $row['media_type']->value : (string) $row['media_type'],
            'num_episodes' => (int) $row['num_episodes'],
            'folder' => $row['folder'],
            'episode_offset' => $row['episode_offset'] !== null ? (int) $row['episode_offset'] : null,
        ], $qb->getQuery()->getArrayResult());
    }

}
