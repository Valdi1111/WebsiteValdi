<?php

namespace App\MangaBundle\Service;

use App\CoreBundle\Service\Library\LibraryRoots as BaseLibraryRoots;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The folders below which the manga admins may add a library: MANGA_LIBRARY_ROOTS.
 */
readonly class LibraryRoots extends BaseLibraryRoots
{
    /**
     * @param list<string|null> $configured
     */
    public function __construct(#[Autowire(env: 'csv:MANGA_LIBRARY_ROOTS')] array $configured)
    {
        parent::__construct($configured, 'MANGA_LIBRARY_ROOTS');
    }
}
