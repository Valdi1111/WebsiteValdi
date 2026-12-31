<?php

namespace App\CoreBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;

/**
 * For the repository of an entity about the files of the file managers, which it knows by `fileManager` and `path`
 * (OpenedFile, TaggedFile): its rows follow the files that the file manager moves and deletes.
 *
 * @mixin ServiceEntityRepository
 */
trait FilePathsTrait
{
    /**
     * After a file or a folder got another path, for every user. What is remembered at the new path was about something
     * else, which is no longer there.
     */
    public function move(string $fileManager, string $from, string $to): void
    {
        $this->forget($fileManager, $to);
        $this->atOrBelow($fileManager, $from)
            ->update()
            // DQL counts the characters from 1, as SQL does
            ->set('f.path', 'CONCAT(:to, SUBSTRING(f.path, :rest))')
            ->setParameter('to', $to)
            ->setParameter('rest', mb_strlen($from) + 1)
            ->getQuery()
            ->execute();
    }

    /**
     * After a file or a folder was deleted, for every user.
     */
    public function forget(string $fileManager, string $path): void
    {
        $this->atOrBelow($fileManager, $path)->delete()->getQuery()->execute();
    }

    /**
     * The rows of a file, or of the files below a folder.
     */
    private function atOrBelow(string $fileManager, string $path): QueryBuilder
    {
        return $this->createQueryBuilder('f')
            ->where('f.fileManager = :fileManager')
            ->andWhere('f.path = :path OR f.path LIKE :below')
            ->setParameter('fileManager', $fileManager)
            ->setParameter('path', $path)
            ->setParameter('below', self::below($path));
    }

    /**
     * A LIKE pattern for everything below a folder, whatever its name has in it.
     */
    private static function below(string $folder): string
    {
        return addcslashes(rtrim($folder, '/'), '%_\\') . '/%';
    }
}
