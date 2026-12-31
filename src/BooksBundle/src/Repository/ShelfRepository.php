<?php

namespace App\BooksBundle\Repository;

use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Shelf>
 *
 * @method Shelf|null find($id, $lockMode = null, $lockVersion = null)
 * @method Shelf|null findOneBy(array $criteria, array $orderBy = null)
 * @method Shelf[]    findAll()
 * @method Shelf[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class ShelfRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Shelf::class);
    }

    /**
     * The shelves of a library by name, with their series and what is known of their sub-folders.
     *
     * @return list<Shelf>
     */
    public function findWithSeries(Library $library): array
    {
        $shelves = [];
        // The second query fills the same objects: in one, the volumes of the series would come once for each sub-folder
        foreach (['s.parts', 's.series'] as $rows) {
            $shelves = $this->createQueryBuilder('s')
                ->addSelect('r')
                ->leftJoin($rows, 'r')
                ->andWhere('s.library = :library')
                ->setParameter('library', $library)
                ->addOrderBy('s.name', \SortDirection::Ascending)
                ->getQuery()
                ->getResult();
        }

        return $shelves;
    }

    /**
     * The translation groups written so far, by name.
     *
     * @return list<string>
     */
    public function findTranslationGroups(): array
    {
        return $this->createQueryBuilder('s')
            ->select('s.translationGroup')
            ->distinct()
            ->andWhere('s.translationGroup IS NOT NULL')
            ->addOrderBy('s.translationGroup', \SortDirection::Ascending)
            ->getQuery()
            ->getSingleColumnResult();
    }

    /**
     * The shelf that a file of the library belongs to: the one of its first folder.
     *
     * @param string $path as Book::$url
     */
    public function findOfFile(Library $library, string $path): ?Shelf
    {
        $folders = explode('/', $path, -1);
        if (count($folders) < 2) {
            return null;
        }
        $shelf = $this->findOneBy(['library' => $library, 'path' => '/' . $folders[1]]);

        // MySQL ignores letter case and accents: the shelf of "/Café" is not the one of "/Cafe"
        return $shelf?->getPath() === '/' . $folders[1] ? $shelf : null;
    }
}
