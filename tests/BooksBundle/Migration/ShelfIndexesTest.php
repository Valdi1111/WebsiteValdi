<?php

namespace App\Tests\BooksBundle\Migration;

use App\BooksBundle\Entity\Shelf;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\UniqueConstraint;
use DoctrineMigrations\Version20261225100000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Shelf names and folders unique per library. The index of the foreign key must be written too: MySQL drops the one it
 * made by itself as soon as another index starts with library_id, and then the schema no longer matches the entity and
 * down() cannot drop the new indexes.
 */
class ShelfIndexesTest extends TestCase
{
    public function testUpWritesEveryIndexOfTheEntity(): void
    {
        $sql = $this->sql('up');
        $entity = new \ReflectionClass(Shelf::class);

        $expected = [];
        foreach ([[Index::class, 'INDEX'], [UniqueConstraint::class, 'UNIQUE INDEX']] as [$attribute, $type]) {
            foreach ($entity->getAttributes($attribute) as $index) {
                $index = $index->newInstance();
                $expected[] = sprintf('ADD %s %s (%s)', $type, $index->name, implode(', ', $index->columns));
            }
        }

        $this->assertCount(3, $expected);
        foreach ($expected as $clause) {
            $this->assertStringContainsString($clause, $sql);
        }
        // Dropped first, for a table where it was written by hand and is still there
        $this->assertStringContainsString('DROP INDEX FK_shelf_library', $sql);
    }

    public function testDownLeavesTheIndexOfTheForeignKey(): void
    {
        $this->assertStringNotContainsString('FK_shelf_library', $this->sql('down'));
    }

    /**
     * The one statement of the migration: applied as a whole, or not at all.
     */
    private function sql(string $direction): string
    {
        require_once dirname(__DIR__, 3) . '/migrations/Version20261225100000.php';
        $migration = new Version20261225100000($this->createStub(Connection::class), new NullLogger());
        $migration->$direction(new Schema());
        $this->assertCount(1, $migration->getSql());

        return $migration->getSql()[0]->getStatement();
    }
}
