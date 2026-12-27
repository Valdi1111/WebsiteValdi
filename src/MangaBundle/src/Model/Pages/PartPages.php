<?php

namespace App\MangaBundle\Model\Pages;

use App\MangaBundle\Exception\MangaException;

/**
 * The pages of a part in their order, from an archive (ArchivePages) or a folder (FolderPages). Page numbers start
 * from 1.
 */
interface PartPages
{
    public function count(): int;

    /**
     * Changes when the pages may have changed.
     */
    public function getVersion(): string;

    /**
     * The bytes of a page.
     */
    public function getPageSize(int $page): int;

    /**
     * Changes when the content of a page changes.
     */
    public function getPageHash(int $page): string;

    /**
     * @return resource the content of a page. It can be read as long as this object exists
     *
     * @throws MangaException
     */
    public function open(int $page);
}
