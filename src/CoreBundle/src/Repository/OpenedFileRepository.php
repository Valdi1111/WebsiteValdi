<?php

namespace App\CoreBundle\Repository;

use App\CoreBundle\Entity\OpenedFile;
use App\CoreBundle\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The files the users opened in the file managers. $fileManager is the key of a root and the paths are inside it, both
 * as FileManagerTrait has them ("/a/b.mkv").
 *
 * Every write is one statement and loads no entity: a player saves its position every few seconds.
 *
 * @extends ServiceEntityRepository<OpenedFile>
 */
class OpenedFileRepository extends ServiceEntityRepository
{
    use FilePathsTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OpenedFile::class);
    }

    /**
     * The file is now the one the user opened last. The position it had stays.
     */
    public function saveOpened(User $user, string $fileManager, string $path): void
    {
        $this->save($user, $fileManager, $path, []);
    }

    public function savePosition(User $user, string $fileManager, string $path, int $position, int $duration): void
    {
        $this->save($user, $fileManager, $path, ['position' => $position, 'duration' => $duration]);
    }

    /**
     * @return array{position: int, duration: int}|null null when the file was never played
     */
    public function findPosition(User $user, string $fileManager, string $path): ?array
    {
        return $this->of($user, $fileManager)
            ->select('f.position', 'f.duration')
            ->andWhere('f.path = :path')
            ->andWhere('f.position IS NOT NULL')
            ->setParameter('path', $path)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * The positions of the files right inside a folder.
     *
     * @return list<array{path: string, position: int, duration: int}>
     */
    public function findPositionsIn(User $user, string $fileManager, string $folder): array
    {
        $below = self::below($folder);

        return $this->of($user, $fileManager)
            ->select('f.path', 'f.position', 'f.duration')
            ->andWhere('f.path LIKE :below')
            ->andWhere('f.path NOT LIKE :deeper')
            ->andWhere('f.position IS NOT NULL')
            ->setParameter('below', $below)
            ->setParameter('deeper', $below . '/%')
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * The files the user opened or played last, the newest first.
     *
     * @return list<array{path: string, position: ?int, duration: ?int, updatedAt: \DateTimeImmutable}>
     */
    public function findRecent(User $user, string $fileManager, int $limit): array
    {
        return $this->of($user, $fileManager)
            ->select('f.path', 'f.position', 'f.duration', 'f.updatedAt')
            ->orderBy('f.updatedAt', 'DESC')
            ->addOrderBy('f.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * Forgets one file, with its position, for the user.
     */
    public function remove(User $user, string $fileManager, string $path): void
    {
        $this->of($user, $fileManager)
            ->delete()
            ->andWhere('f.path = :path')
            ->setParameter('path', $path)
            ->getQuery()
            ->execute();
    }

    /**
     * Forgets every file of a file manager, with their positions, for the user.
     */
    public function clear(User $user, string $fileManager): void
    {
        $this->of($user, $fileManager)->delete()->getQuery()->execute();
    }

    /**
     * Adds the file or changes its row, with the time of now.
     *
     * @param array<string, int> $values other columns to set
     */
    private function save(User $user, string $fileManager, string $path, array $values): void
    {
        if (mb_strlen($path) > OpenedFile::PATH_MAX_LENGTH) {
            return;
        }
        $values['updated_at'] = new \DateTimeImmutable();
        $row = ['user_id' => $user->getId(), 'file_manager' => $fileManager, 'path' => $path, ...$values];
        $columns = array_keys($row);

        $this->getEntityManager()->getConnection()->executeStatement(
            sprintf(
                'INSERT INTO filemanager_opened_file (%s) VALUES (%s) ON DUPLICATE KEY UPDATE %s',
                implode(', ', $columns),
                implode(', ', array_map(static fn (string $column): string => ':' . $column, $columns)),
                implode(', ', array_map(static fn (string $column): string => $column . ' = :' . $column, array_keys($values))),
            ),
            $row,
            ['updated_at' => Types::DATETIME_IMMUTABLE],
        );
    }

    private function of(User $user, string $fileManager): QueryBuilder
    {
        return $this->createQueryBuilder('f')
            ->where('f.user = :user')
            ->andWhere('f.fileManager = :fileManager')
            ->setParameter('user', $user->getId())
            ->setParameter('fileManager', $fileManager);
    }
}
