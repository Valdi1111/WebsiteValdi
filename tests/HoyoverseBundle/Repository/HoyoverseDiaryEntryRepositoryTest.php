<?php

namespace App\Tests\HoyoverseBundle\Repository;

use App\HoyoverseBundle\Entity\HoyoverseDiaryEntry;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Model\Diary\GameDiaryCurrency;
use App\HoyoverseBundle\Repository\HoyoverseDiaryEntryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks the queries the repository builds, without a database: the entity manager stops at createQuery().
 */
class HoyoverseDiaryEntryRepositoryTest extends TestCase
{
    /**
     * @return iterable<string, array{\Closure(HoyoverseDiaryEntryRepository, HoyoverseGameProfile): mixed}>
     */
    public static function reads(): iterable
    {
        $currency = GameDiaryCurrency::PRIMOGEM;
        yield 'months' => [static fn ($repository, $profile) => $repository->findDistinctPeriods($profile)];
        yield 'total' => [static fn ($repository, $profile) => $repository->getTotalForPeriod($profile, '2026-11', $currency)];
        yield 'sources' => [static fn ($repository, $profile) => $repository->getActionBreakdown($profile, '2026-11', $currency)];
        yield 'days' => [static fn ($repository, $profile) => $repository->getEntriesForDailyTrend($profile, '2026-11', $currency)];
        yield 'ledger' => [static fn ($repository, $profile) => $repository->findPaginated($profile, '2026-11', $currency, null, null)];
        yield 'history' => [static fn ($repository, $profile) => $repository->findMonthlySources($profile, $currency, 12)];
    }

    #[DataProvider('reads')]
    public function testThePagesOfTheSiteDoNotReadTheEntriesOfAnUnfinishedSync(\Closure $read): void
    {
        $queries = [];
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getClassMetadata')->willReturn(new ClassMetadata(HoyoverseDiaryEntry::class));
        $em->method('createQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder($em));
        $em->method('createQuery')->willReturnCallback(static function (string $dql) use (&$queries): never {
            $queries[] = $dql;
            throw new \RuntimeException('query captured');
        });
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($em);

        try {
            $read(new HoyoverseDiaryEntryRepository($registry), new HoyoverseGameProfile());
            self::fail('The query should have been captured');
        } catch (\RuntimeException $e) {
            self::assertSame('query captured', $e->getMessage());
        }
        self::assertStringContainsString('e.staged = false', $queries[0]);
    }
}
