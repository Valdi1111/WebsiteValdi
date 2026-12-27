<?php

namespace App\HoyoverseBundle\Repository;

use App\HoyoverseBundle\Entity\HoyoverseDiaryMonth;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Model\Diary\DiaryMonthStatus;
use App\HoyoverseBundle\Model\Diary\GameDiaryCurrency;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<HoyoverseDiaryMonth>
 */
class HoyoverseDiaryMonthRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HoyoverseDiaryMonth::class);
    }

    public function findMonth(HoyoverseGameProfile $profile, GameDiaryCurrency $currency, string $period): ?HoyoverseDiaryMonth
    {
        return $this->findOneBy(['gameProfile' => $profile, 'currency' => $currency, 'period' => $period]);
    }

    /**
     * @return list<HoyoverseDiaryMonth> newest month first
     */
    public function findByProfile(HoyoverseGameProfile $profile): array
    {
        return $this->findBy(['gameProfile' => $profile], ['period' => 'DESC', 'currency' => 'ASC']);
    }

    /**
     * Ends the running sync of a month at a page that failed. A query, because the failure may have closed the entity
     * manager. The state may be one page ahead: the page was saved, then the message of the next one was not sent.
     */
    public function markFailed(int $gameProfileId, GameDiaryCurrency $currency, string $period, int $page, string $error, \DateTimeImmutable $now): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->update(HoyoverseDiaryMonth::class, 'm')
            ->set('m.status', ':failed')
            ->set('m.error', ':error')
            ->set('m.updatedAt', ':now')
            ->set('m.version', 'm.version + 1')
            ->where('m.gameProfile = :profile')
            ->andWhere('m.currency = :currency')
            ->andWhere('m.period = :period')
            ->andWhere('m.status = :running')
            ->andWhere('m.page BETWEEN :page AND :page + 1')
            ->setParameter('failed', DiaryMonthStatus::Failed)
            ->setParameter('error', mb_substr($error, 0, 255))
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->setParameter('profile', $gameProfileId)
            ->setParameter('currency', $currency)
            ->setParameter('period', $period)
            ->setParameter('running', DiaryMonthStatus::Running)
            ->setParameter('page', $page)
            ->getQuery()
            ->execute();
    }
}
