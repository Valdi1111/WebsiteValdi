<?php

namespace App\Tests\CoreBundle\Repository;

use App\CoreBundle\Entity\OpenedFile;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Repository\OpenedFileRepository;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The queries on the opened files, as Doctrine reads them, without a database.
 */
class OpenedFileRepositoryTest extends KernelTestCase
{
    use RepositoryDqlTrait;

    private function repository(): OpenedFileRepository
    {
        return new OpenedFileRepository($this->recordingRegistry(OpenedFile::class));
    }

    public function testThePositionsAreTheOnesOfTheUserInThatFileManager(): void
    {
        $this->assertNull($this->repository()->findPosition(new User(), 'videos', '/a.mkv'));
        $this->assertSame([], $this->repository()->findPositionsIn(new User(), 'videos', '/dir'));

        $this->assertCount(2, $this->recordedDql);
        foreach ($this->recordedDql as $dql) {
            $compiled = $this->compileDql($dql);
            $this->assertStringContainsString('user_id = ? AND', $compiled['sql']);
            $this->assertStringContainsString('file_manager = ?', $compiled['sql']);
            $this->assertStringContainsString('position IS NOT NULL', $compiled['sql']);
            $this->assertSame([], $compiled['deprecations']);
        }
    }

    public function testTheRecentFilesAreTheNewestOfTheUser(): void
    {
        $this->assertSame([], $this->repository()->findRecent(new User(), 'videos', 200));

        $compiled = $this->compileDql($this->recordedDql[0]);
        $this->assertMatchesRegularExpression('/WHERE \S*user_id = \? AND \S*file_manager = \? ORDER BY \S*updated_at DESC, \S*id DESC$/', $compiled['sql']);
        $this->assertSame([], $compiled['deprecations']);
    }

    public function testRemovingAndClearingAreOfOneUserAndOneFileManager(): void
    {
        $this->repository()->remove(new User(), 'videos', '/a.mkv');
        $this->repository()->clear(new User(), 'videos');

        $this->assertSame(
            ['DELETE FROM filemanager_opened_file WHERE user_id = ? AND file_manager = ? AND path = ?', 'DELETE FROM filemanager_opened_file WHERE user_id = ? AND file_manager = ?'],
            array_map(fn (string $dql): string => $this->compileDql($dql)['sql'], $this->recordedDql),
        );
    }

    public function testAMoveFirstForgetsWhatWasAtTheNewPath(): void
    {
        $this->repository()->move('videos', '/old', '/new');

        $this->assertCount(2, $this->recordedDql);
        [$delete, $update] = array_map($this->compileDql(...), $this->recordedDql);
        $this->assertStringStartsWith('DELETE FROM filemanager_opened_file WHERE file_manager = ? AND (path = ? OR path LIKE ?)', $delete['sql']);
        $this->assertStringStartsWith('UPDATE filemanager_opened_file SET path = CONCAT(?, SUBSTRING(path FROM ?)) WHERE file_manager = ? AND (path = ? OR path LIKE ?)', $update['sql']);
        $this->assertSame([], $delete['deprecations'] + $update['deprecations']);
    }

    public function testASaveIsOneStatement(): void
    {
        $statements = [];
        $connection = $this->createStub(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql, array $row) use (&$statements): int {
            $statements[] = [$sql, $row];

            return 1;
        });
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getClassMetadata')->willReturn(new ClassMetadata(OpenedFile::class));
        $entityManager->method('getConnection')->willReturn($connection);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($entityManager);
        $repository = new OpenedFileRepository($registry);

        $repository->savePosition(new User(), 'videos', '/a.mkv', 754, 1440);
        // Without the columns of the position: the one it had stays
        $repository->saveOpened(new User(), 'videos', '/a.mkv');
        // Longer than the column
        $repository->savePosition(new User(), 'videos', '/' . str_repeat('è', OpenedFile::PATH_MAX_LENGTH), 1, 2);

        $this->assertCount(2, $statements);
        [$sql, $row] = $statements[0];
        $this->assertSame(
            'INSERT INTO filemanager_opened_file (user_id, file_manager, path, position, duration, updated_at) VALUES (:user_id, :file_manager, :path, :position, :duration, :updated_at)'
            . ' ON DUPLICATE KEY UPDATE position = :position, duration = :duration, updated_at = :updated_at',
            $sql,
        );
        $this->assertStringEndsWith('VALUES (:user_id, :file_manager, :path, :updated_at) ON DUPLICATE KEY UPDATE updated_at = :updated_at', $statements[1][0]);
        $this->assertSame(['videos', '/a.mkv', 754, 1440], [$row['file_manager'], $row['path'], $row['position'], $row['duration']]);
    }
}
