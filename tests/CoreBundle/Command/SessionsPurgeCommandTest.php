<?php

namespace App\Tests\CoreBundle\Command;

use App\CoreBundle\Command\SessionsPurgeCommand;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * core:sessions:purge on an in-memory table, so no database is needed: the connection stub answers the SELECT and the
 * two DELETE of the command.
 */
class SessionsPurgeCommandTest extends TestCase
{
    private const int NOW = 1_800_000_000;

    /** @var array<string, int> end of each session (sess_lifetime) by id */
    private array $sessions = [];

    /** @var array<string, int> last use of each remember-me login (lastUsed) by series */
    private array $rememberMe = [];

    /** @var (\Closure(string): void)|null runs before each DELETE, to simulate a request meanwhile */
    private ?\Closure $beforeDelete = null;

    private function createConnection(): Connection
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(function (string $sql, array $params): array {
            $this->assertSame('SELECT sess_id FROM sessions WHERE sess_lifetime < ?', $sql);

            return array_keys(array_filter($this->sessions, static fn (int $end): bool => $end < $params[0]));
        });
        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $params, array $types = []): int {
            if (str_contains($sql, 'rememberme_token')) {
                $this->assertSame('DELETE FROM rememberme_token WHERE lastUsed < ?', $sql);
                $this->assertSame([Types::DATETIME_IMMUTABLE], $types);
                $before = count($this->rememberMe);
                $this->rememberMe = array_filter($this->rememberMe, static fn (int $lastUse): bool => $lastUse >= $params[0]->getTimestamp());

                return $before - count($this->rememberMe);
            }

            // By primary key: any other condition makes MySQL lock the sessions in use
            $this->assertSame('DELETE FROM sessions WHERE sess_id = ? AND sess_lifetime < ?', $sql);
            [$id, $time] = $params;
            if ($this->beforeDelete !== null) {
                ($this->beforeDelete)($id);
            }
            if (($this->sessions[$id] ?? $time) >= $time) {
                return 0;
            }
            unset($this->sessions[$id]);

            return 1;
        });

        return $connection;
    }

    private function purge(): CommandTester
    {
        $tester = new CommandTester(new SessionsPurgeCommand($this->createConnection(), new MockClock('@'.self::NOW), 604800));
        $this->assertSame(Command::SUCCESS, $tester->execute([]));

        return $tester;
    }

    public function testDeletesOnlyTheExpiredSessions(): void
    {
        $this->sessions = ['old' => self::NOW - 86400, 'just-expired' => self::NOW - 1, 'last-second' => self::NOW, 'open' => self::NOW + 1440];

        $tester = $this->purge();

        $this->assertSame(['last-second', 'open'], array_keys($this->sessions));
        $this->assertStringContainsString('2 expired session(s) and 0 remember-me login(s) deleted.', $tester->getDisplay());
    }

    public function testKeepsASessionRenewedMeanwhile(): void
    {
        $this->sessions = ['first' => self::NOW - 10, 'renewed' => self::NOW - 10];
        $this->beforeDelete = function (string $id): void {
            if ($id === 'first') {
                $this->sessions['renewed'] = self::NOW + 1440;
            }
        };

        $tester = $this->purge();

        $this->assertSame(['renewed'], array_keys($this->sessions));
        $this->assertStringContainsString('1 expired session(s) and 0 remember-me login(s) deleted.', $tester->getDisplay());
    }

    /**
     * As PersistentRememberMeHandler, which refuses a login whose last use is further back than the lifetime.
     */
    public function testDeletesTheRememberMeLoginsNotUsedForTheirLifetime(): void
    {
        $this->rememberMe = ['forgotten' => self::NOW - 30 * 86400, 'just-expired' => self::NOW - 604801, 'last-second' => self::NOW - 604800, 'in-use' => self::NOW - 60];

        $tester = $this->purge();

        $this->assertSame(['last-second', 'in-use'], array_keys($this->rememberMe));
        $this->assertStringContainsString('0 expired session(s) and 2 remember-me login(s) deleted.', $tester->getDisplay());
    }
}
