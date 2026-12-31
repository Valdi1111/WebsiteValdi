<?php

namespace App\CoreBundle\Repository;

use App\CoreBundle\Entity\FileTag;
use App\CoreBundle\Entity\TaggedFile;
use App\CoreBundle\Model\FileManager\FileTagColor;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The tags of the file managers. $fileManager is the key of a root, as FileManagerTrait has it.
 *
 * @extends ServiceEntityRepository<FileTag>
 */
class FileTagRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FileTag::class);
    }

    /**
     * The tags of a file manager by name, each with how many files and folders have it.
     *
     * @return list<array{id: int, name: string, color: FileTagColor, count: int}>
     */
    public function findAllOf(string $fileManager): array
    {
        return $this->createQueryBuilder('t')
            ->select('t.id', 't.name', 't.color', 'COUNT(f.id) AS count')
            ->leftJoin(TaggedFile::class, 'f', Join::ON, 'f.tag = t.id')
            ->where('t.fileManager = :fileManager')
            ->groupBy('t.id', 't.name', 't.color')
            ->orderBy('t.name')
            ->setParameter('fileManager', $fileManager)
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * Adds a tag, unless one with this name is there: that one stays as it is.
     *
     * @return int the id of the tag with this name
     */
    public function add(string $fileManager, string $name, FileTagColor $color): int
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement(
            'INSERT INTO filemanager_tag (file_manager, name, color) VALUES (:file_manager, :name, :color) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)',
            ['file_manager' => $fileManager, 'name' => $name, 'color' => $color->value],
        );

        return (int) $connection->lastInsertId();
    }

    /**
     * @return bool false when another tag has this name: nothing has changed
     */
    public function change(string $fileManager, int $id, string $name, FileTagColor $color): bool
    {
        try {
            $this->createQueryBuilder('t')
                ->update()
                ->set('t.name', ':name')
                ->set('t.color', ':color')
                ->where('t.id = :id')
                ->andWhere('t.fileManager = :fileManager')
                ->setParameter('name', $name)
                ->setParameter('color', $color)
                ->setParameter('id', $id)
                ->setParameter('fileManager', $fileManager)
                ->getQuery()
                ->execute();
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * The files with the tag lose it (TaggedFile).
     */
    public function remove(string $fileManager, int $id): void
    {
        $this->createQueryBuilder('t')
            ->delete()
            ->where('t.id = :id')
            ->andWhere('t.fileManager = :fileManager')
            ->setParameter('id', $id)
            ->setParameter('fileManager', $fileManager)
            ->getQuery()
            ->execute();
    }
}
