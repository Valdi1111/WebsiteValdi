<?php

namespace App\Tests\CoreBundle\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\AbortMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * MySQL commits implicitly on DDL, so a migration that runs DDL must not be wrapped in a transaction: doctrine/migrations
 * would find it already committed and log a deprecation. A migration that only changes data keeps the default, so its
 * statements stay atomic. Each migration runs against a stubbed connection, which records the SQL it would execute.
 */
class MigrationsTransactionalModeTest extends TestCase
{
    private const string DDL_PATTERN = '/^\s*(CREATE|ALTER|DROP|RENAME|TRUNCATE)\b/i';

    /**
     * @return iterable<string, array{string}>
     */
    public static function migrationProvider(): iterable
    {
        $files = glob(dirname(__DIR__, 3) . '/src/Migrations/Version*.php') ?: [];
        foreach ($files as $file) {
            yield basename($file, '.php') => [$file];
        }
    }

    public function testMigrationsAreFound(): void
    {
        $this->assertNotEmpty(iterator_to_array(self::migrationProvider()));
    }

    #[DataProvider('migrationProvider')]
    public function testTransactionalModeMatchesTheStatements(string $file): void
    {
        $executed = [];
        $migration = $this->instantiate($file, $executed);

        $migration->up(new Schema());
        try {
            $migration->down(new Schema());
        } catch (AbortMigration|IrreversibleMigration) {
            // A down() that refuses to run adds nothing to check
        }

        $statements = array_merge(
            array_map(static fn ($query): string => $query->getStatement(), $migration->getSql()),
            $executed,
        );
        $runsDdl = [] !== preg_grep(self::DDL_PATTERN, $statements);
        $name = basename($file, '.php');

        if ($runsDdl) {
            $this->assertFalse($migration->isTransactional(), sprintf('%s runs DDL, which MySQL commits implicitly: isTransactional() must return false.', $name));
        } else {
            $this->assertTrue($migration->isTransactional(), sprintf('%s only changes data: remove its isTransactional() override, so its statements run in one transaction.', $name));
        }
    }

    /**
     * "make:migration" run on an empty database writes a migration that creates every table again. It fails on a server
     * that has them, and the deploy stops with the workers off.
     */
    public function testNoMigrationCreatesATableThatIsThere(): void
    {
        $tables = [];
        foreach (self::migrationProvider() as $name => [$file]) {
            $executed = [];
            $migration = $this->instantiate($file, $executed);
            $migration->up(new Schema());

            foreach ([...$executed, ...array_map(static fn ($query): string => $query->getStatement(), $migration->getSql())] as $sql) {
                if (preg_match('/^\s*CREATE TABLE (?!IF NOT EXISTS)`?(\w+)/i', $sql, $matches)) {
                    $this->assertArrayNotHasKey($matches[1], $tables, sprintf('%s creates the table "%s", which %s has created.', $name, $matches[1], $tables[$matches[1]] ?? ''));
                    $tables[$matches[1]] = $name;
                } elseif (preg_match('/^\s*DROP TABLE (?:IF EXISTS )?`?(\w+)/i', $sql, $matches)) {
                    unset($tables[$matches[1]]);
                } elseif (preg_match('/^\s*(?:RENAME TABLE|ALTER TABLE) `?(\w+)`? (?:TO|RENAME TO|RENAME) `?(\w+)`?\s*$/i', $sql, $matches)) {
                    $tables[$matches[2]] = $tables[$matches[1]] ?? $name;
                    unset($tables[$matches[1]]);
                }
            }
        }

        $this->assertNotEmpty($tables);
    }

    /**
     * @param list<string> $executed receives the statements the migration runs directly on the connection
     */
    private function instantiate(string $file, array &$executed): AbstractMigration
    {
        $class = 'App\\Migrations\\' . basename($file, '.php');

        $connection = $this->createStub(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$executed): int {
            $executed[] = $sql;

            return 0;
        });

        $migration = new $class($connection, new NullLogger());
        $this->assertInstanceOf(AbstractMigration::class, $migration);

        return $migration;
    }
}
