<?php

namespace App\Tests\CoreBundle\Repository;

use App\CoreBundle\Entity\FileTag;
use App\CoreBundle\Entity\TaggedFile;
use App\CoreBundle\Model\FileManager\FileTagColor;
use App\CoreBundle\Repository\FileTagRepository;
use App\CoreBundle\Repository\TaggedFileRepository;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The queries on the tags of the files, as Doctrine reads them, without a database.
 */
class FileTagRepositoriesTest extends KernelTestCase
{
    use RepositoryDqlTrait;

    /**
     * @return list<string> the SQL of the queries recorded so far
     */
    private function sql(): array
    {
        return array_map(function (string $dql): string {
            $compiled = $this->compileDql($dql);
            $this->assertSame([], $compiled['deprecations'], $dql);

            // Without the numbers of the aliases
            return (string) preg_replace(['/\b[a-z]\d_\./', '/ AS \w+_\d+\b/', '/ [a-z]\d_\b/'], '', $compiled['sql']);
        }, $this->recordedDql);
    }

    public function testTheTagsOfAFileManagerWithTheirFiles(): void
    {
        $this->assertSame([], new FileTagRepository($this->recordingRegistry(FileTag::class))->findAllOf('videos'));

        $this->assertSame(
            ['SELECT id, name, color, COUNT(id) FROM filemanager_tag LEFT JOIN filemanager_tagged_file ON (tag_id = id) WHERE file_manager = ? GROUP BY id, name, color ORDER BY name ASC'],
            $this->sql(),
        );
    }

    public function testATagIsChangedInItsFileManagerOnly(): void
    {
        $repository = new FileTagRepository($this->recordingRegistry(FileTag::class));

        $this->assertTrue($repository->change('videos', 3, 'New', FileTagColor::Red));
        $repository->remove('videos', 3);

        $this->assertSame(
            ['UPDATE filemanager_tag SET name = ?, color = ? WHERE id = ? AND file_manager = ?', 'DELETE FROM filemanager_tag WHERE id = ? AND file_manager = ?'],
            $this->sql(),
        );
    }

    public function testTheFilesOfATagAreOfOneFileManager(): void
    {
        $repository = new TaggedFileRepository($this->recordingRegistry(TaggedFile::class));

        $repository->findTagsIn('videos', '/dir');
        $repository->findTagsOf('videos', ['/a.mkv']);
        $repository->findPathsWith('videos', [3, 7]);
        $repository->remove('videos', [3], ['/a.mkv']);

        $this->assertSame([
            'SELECT path, tag_id FROM filemanager_tagged_file WHERE file_manager = ? AND path LIKE ? AND path NOT LIKE ?',
            'SELECT path, tag_id FROM filemanager_tagged_file WHERE file_manager = ? AND path IN (?)',
            'SELECT path FROM filemanager_tagged_file WHERE file_manager = ? AND tag_id IN (?) GROUP BY path HAVING COUNT(id) = ?',
            'DELETE FROM filemanager_tagged_file WHERE file_manager = ? AND path IN (?) AND tag_id IN (?)',
        ], $this->sql());
    }

    public function testTheTagsFollowTheFiles(): void
    {
        $repository = new TaggedFileRepository($this->recordingRegistry(TaggedFile::class));

        $repository->move('videos', '/old', '/new');

        $this->assertSame([
            'DELETE FROM filemanager_tagged_file WHERE file_manager = ? AND (path = ? OR path LIKE ?)',
            'UPDATE filemanager_tagged_file SET path = CONCAT(?, SUBSTRING(path FROM ?)) WHERE file_manager = ? AND (path = ? OR path LIKE ?)',
        ], $this->sql());
    }

    public function testManyFilesAreTaggedAFewHundredAtATime(): void
    {
        $statements = [];
        $connection = $this->createStub(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql, array $values) use (&$statements): int {
            $statements[] = [$sql, $values];

            return 1;
        });
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getClassMetadata')->willReturn(new ClassMetadata(TaggedFile::class));
        $entityManager->method('getConnection')->willReturn($connection);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($entityManager);

        new TaggedFileRepository($registry)->add('videos', [3, 7], array_map(static fn (int $number): string => "/$number.mkv", range(1, 501)));

        $this->assertSame([1500, 3, 1500, 3], array_map(static fn (array $statement): int => count($statement[1]), $statements));
        $this->assertSame(['INSERT INTO filemanager_tagged_file (tag_id, file_manager, path) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE tag_id = tag_id', [7, 'videos', '/501.mkv']], $statements[3]);
    }
}
