<?php

namespace App\CoreBundle\Repository;

use App\CoreBundle\Entity\OpenedFile;
use App\CoreBundle\Entity\TaggedFile;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Which files and folders have which tags. $fileManager is the key of a root and the paths are inside it, both as
 * FileManagerTrait has them ("/a/b.mkv"). The tags are given by id.
 *
 * @extends ServiceEntityRepository<TaggedFile>
 */
class TaggedFileRepository extends ServiceEntityRepository
{
    use FilePathsTrait;

    /** Rows of one INSERT */
    private const int INSERT_ROWS = 500;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TaggedFile::class);
    }

    /**
     * The tags of the files and folders right inside a folder.
     *
     * @return array<string, list<int>> by path, without the ones that have none
     */
    public function findTagsIn(string $fileManager, string $folder): array
    {
        $below = self::below($folder);

        return self::byPath($this->tagsOf($fileManager)
            ->andWhere('f.path LIKE :below')
            ->andWhere('f.path NOT LIKE :deeper')
            ->setParameter('below', $below)
            ->setParameter('deeper', $below . '/%'));
    }

    /**
     * @param list<string> $paths
     *
     * @return array<string, list<int>> by path, without the ones that have none
     */
    public function findTagsOf(string $fileManager, array $paths): array
    {
        return self::byPath($this->tagsOf($fileManager)
            ->andWhere('f.path IN (:paths)')
            ->setParameter('paths', $paths));
    }

    /**
     * @param list<int> $tags
     *
     * @return list<string> the paths with every one of the tags
     */
    public function findPathsWith(string $fileManager, array $tags): array
    {
        return $this->createQueryBuilder('f')
            ->select('f.path')
            ->where('f.fileManager = :fileManager')
            ->andWhere('f.tag IN (:tags)')
            ->groupBy('f.path')
            ->having('COUNT(f.id) = :count')
            ->setParameter('fileManager', $fileManager)
            ->setParameter('tags', $tags)
            ->setParameter('count', count($tags))
            ->getQuery()
            ->getSingleColumnResult();
    }

    /**
     * Gives every tag to every path. The ones that have it already stay as they are.
     *
     * @param list<int>    $tags
     * @param list<string> $paths at most OpenedFile::PATH_MAX_LENGTH characters each
     */
    public function add(string $fileManager, array $tags, array $paths): void
    {
        $connection = $this->getEntityManager()->getConnection();
        foreach ($tags as $tag) {
            foreach (array_chunk($paths, self::INSERT_ROWS) as $chunk) {
                $connection->executeStatement(
                    sprintf(
                        'INSERT INTO filemanager_tagged_file (tag_id, file_manager, path) VALUES %s ON DUPLICATE KEY UPDATE tag_id = tag_id',
                        implode(', ', array_fill(0, count($chunk), '(?, ?, ?)')),
                    ),
                    array_merge(...array_map(static fn (string $path): array => [$tag, $fileManager, $path], $chunk)),
                );
            }
        }
    }

    /**
     * @param list<int>    $tags
     * @param list<string> $paths
     */
    public function remove(string $fileManager, array $tags, array $paths): void
    {
        $this->createQueryBuilder('f')
            ->delete()
            ->where('f.fileManager = :fileManager')
            ->andWhere('f.path IN (:paths)')
            ->andWhere('f.tag IN (:tags)')
            ->setParameter('fileManager', $fileManager)
            ->setParameter('paths', $paths)
            ->setParameter('tags', $tags)
            ->getQuery()
            ->execute();
    }

    /**
     * After a file was copied: the copy has the same tags.
     */
    public function copy(string $fileManager, string $from, string $to): void
    {
        $this->forget($fileManager, $to);
        if (mb_strlen($to) > OpenedFile::PATH_MAX_LENGTH) {
            return;
        }
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO filemanager_tagged_file (tag_id, file_manager, path) SELECT tag_id, file_manager, :to FROM filemanager_tagged_file WHERE file_manager = :file_manager AND path = :from',
            ['to' => $to, 'file_manager' => $fileManager, 'from' => $from],
        );
    }

    private function tagsOf(string $fileManager): QueryBuilder
    {
        return $this->createQueryBuilder('f')
            ->select('f.path', 'IDENTITY(f.tag) AS tag')
            ->where('f.fileManager = :fileManager')
            ->setParameter('fileManager', $fileManager);
    }

    /**
     * @return array<string, list<int>>
     */
    private static function byPath(QueryBuilder $rows): array
    {
        $tags = [];
        foreach ($rows->getQuery()->getArrayResult() as ['path' => $path, 'tag' => $tag]) {
            $tags[$path][] = (int) $tag;
        }

        return $tags;
    }
}
