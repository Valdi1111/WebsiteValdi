<?php

namespace App\Tests\KurogamesBundle\Command;

use App\KurogamesBundle\Command\KurogamesFetchGameProfilesCommand;
use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Exception\KurogamesAuthException;
use App\KurogamesBundle\Repository\KurogamesAccountRepository;
use App\KurogamesBundle\Service\KurogamesProfileSyncService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * kurogames:fetch-game-profiles around a stubbed profile sync (the shared flow is in AbstractFetchGameProfilesCommandTest).
 */
class KurogamesFetchGameProfilesCommandTest extends TestCase
{
    private static function createAccount(int $id): KurogamesAccount
    {
        $account = new KurogamesAccount();
        (new \ReflectionProperty(KurogamesAccount::class, 'id'))->setValue($account, $id);

        return $account;
    }

    public function testSyncsTheAccountAndPrintsTheKuroColumns(): void
    {
        $account = self::createAccount(3);
        $repository = $this->createStub(KurogamesAccountRepository::class);
        $repository->method('find')->willReturnCallback(static fn (int $id): ?KurogamesAccount => 3 === $id ? $account : null);

        $synced = [];
        $sync = $this->createStub(KurogamesProfileSyncService::class);
        $sync->method('syncProfiles')->willReturnCallback(static function (KurogamesAccount $account) use (&$synced): array {
            $synced[] = $account;

            return [(new KurogamesGameProfile())
                ->setGameId(3)
                ->setGameName('Wuthering Waves')
                ->setGameUid('600123456')
                ->setNickname('Rover')
                ->setLevel(62)
                ->setRegion('Europe')
                ->setServerId('6eb2a235b30d05efd77bedb5cf60999e')
                ->setParsedRegion('Europe')
                ->setParsedTimezone('Europe')];
        });

        $tester = new CommandTester(new KurogamesFetchGameProfilesCommand($repository, $sync));
        $exitCode = $tester->execute(['accountId' => '3']);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame([$account], $synced);
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('Fetching the game profiles of 1 Kuro Games account(s)', $display);
        self::assertStringContainsString('Region Timezone GameId Server ServerId', $display);
        self::assertStringContainsString('Wuthering Waves 600123456 Rover 62 Europe Europe 3 Europe 6eb2a235b30d05efd77bedb5cf60999e', $display);
    }

    public function testARefusedSessionFailsWithoutStoppingTheOtherAccounts(): void
    {
        $repository = $this->createStub(KurogamesAccountRepository::class);
        $repository->method('findAll')->willReturn([self::createAccount(1), self::createAccount(2)]);

        $sync = $this->createStub(KurogamesProfileSyncService::class);
        $sync->method('syncProfiles')->willReturnCallback(static function (KurogamesAccount $account): array {
            if (1 === $account->getId()) {
                throw new KurogamesAuthException();
            }

            return [];
        });

        $tester = new CommandTester(new KurogamesFetchGameProfilesCommand($repository, $sync));
        $exitCode = $tester->execute([]);

        self::assertSame(Command::FAILURE, $exitCode);
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('Failed to fetch the game profiles of account #1: The Kuro Games login is no longer valid.', $display);
        self::assertStringContainsString('Account #2 has no game profiles.', $display);
    }
}
