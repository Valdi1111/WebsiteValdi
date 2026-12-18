<?php

namespace App\Tests\ElementagamesBundle\Command;

use App\ElementagamesBundle\Command\ElementagamesFetchGameProfilesCommand;
use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Exception\ElementagamesAuthException;
use App\ElementagamesBundle\Repository\ElementagamesAccountRepository;
use App\ElementagamesBundle\Service\ElementagamesProfileSyncService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * elementagames:fetch-game-profiles around a stubbed profile sync (the shared flow is in AbstractFetchGameProfilesCommandTest).
 */
class ElementagamesFetchGameProfilesCommandTest extends TestCase
{
    /**
     * @param list<ElementagamesAccount> $accounts
     */
    private function createTester(array $accounts, \Closure $sync): CommandTester
    {
        $repository = $this->createStub(ElementagamesAccountRepository::class);
        $repository->method('findAll')->willReturn($accounts);
        $repository->method('find')->willReturnCallback(static function (int $id) use ($accounts): ?ElementagamesAccount {
            foreach ($accounts as $account) {
                if ($account->getId() === $id) {
                    return $account;
                }
            }

            return null;
        });

        $syncService = $this->createStub(ElementagamesProfileSyncService::class);
        $syncService->method('syncProfiles')->willReturnCallback($sync);

        return new CommandTester(new ElementagamesFetchGameProfilesCommand($repository, $syncService));
    }

    private static function createAccount(int $id): ElementagamesAccount
    {
        $account = new ElementagamesAccount();
        (new \ReflectionProperty(ElementagamesAccount::class, 'id'))->setValue($account, $id);

        return $account;
    }

    private static function addProfile(ElementagamesAccount $account): void
    {
        $account->addGameProfile(
            (new ElementagamesGameProfile())->setGameName('Silver Palace')->setGameUid('978000123456')->setNickname('Silverette')->setLevel(34)->setParsedRegion('EU')->setParsedTimezone('Etc/GMT-1')
        );
    }

    public function testSyncsEveryAccountAndReportsARefusedSession(): void
    {
        $synced = [];
        $tester = $this->createTester(
            [self::createAccount(1), self::createAccount(2)],
            static function (ElementagamesAccount $account) use (&$synced): void {
                $synced[] = $account->getId();
                if ($account->getId() === 1) {
                    throw new ElementagamesAuthException(apiCode: 28);
                }
                self::addProfile($account);
            },
        );

        $exitCode = $tester->execute([]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertSame([1, 2], $synced);
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('Fetching the game profiles of 2 Elementa Games account(s)', $display);
        self::assertStringContainsString('Failed to fetch the game profiles of account #1: The Elementa Games session is no longer valid, please log in again.', $display);
        self::assertStringContainsString('Silver Palace 978000123456 Silverette 34 EU Etc/GMT-1', $display);
        self::assertStringContainsString('The fetch failed for 1 of 2 account(s).', $display);
    }

    public function testSyncsOneAccountById(): void
    {
        $synced = [];
        $tester = $this->createTester(
            [self::createAccount(1), self::createAccount(2)],
            static function (ElementagamesAccount $account) use (&$synced): void {
                $synced[] = $account->getId();
                self::addProfile($account);
            },
        );

        self::assertSame(Command::SUCCESS, $tester->execute(['accountId' => '2']));
        self::assertSame([2], $synced);
        self::assertSame(Command::FAILURE, $tester->execute(['accountId' => '9']));
        self::assertStringContainsString('Elementa Games account #9 not found.', $tester->getDisplay());
    }
}
