<?php

namespace App\GamesBundle\Repository;

use App\GamesBundle\Entity\TimelineEntry;
use App\GamesBundle\Model\Timeline\TimelineKind;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TimelineEntry>
 */
class TimelineEntryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TimelineEntry::class);
    }

    /**
     * @param list<TimelineKind> $kinds
     *
     * @return list<TimelineEntry>
     */
    public function findOfGame(string $game, array $kinds): array
    {
        return $this->findBy(['game' => $game, 'kind' => $kinds]);
    }

    /**
     * Entries whose end, in the time it is written in, is not before a date: at most a day away from the same test on
     * the instants.
     *
     * @param list<string> $games
     *
     * @return list<TimelineEntry>
     */
    public function findEndingAfter(array $games, \DateTimeImmutable $date): array
    {
        return $this->createQueryBuilder('e')
            ->where('e.game IN (:games)')
            ->andWhere('e.end.at >= :date')
            ->setParameter('games', $games)
            ->setParameter('date', $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'))
            ->orderBy('e.end.at', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @param list<TimelineEntry> $added
     * @param list<TimelineEntry> $removed
     */
    public function save(array $added, array $removed): void
    {
        foreach ($added as $entry) {
            $this->getEntityManager()->persist($entry);
        }
        foreach ($removed as $entry) {
            $this->getEntityManager()->remove($entry);
        }
        $this->getEntityManager()->flush();
    }
}
