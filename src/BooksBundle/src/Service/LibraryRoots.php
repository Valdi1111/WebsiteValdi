<?php

namespace App\BooksBundle\Service;

use App\CoreBundle\Service\Library\LibraryRoots as BaseLibraryRoots;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The folders below which the books admins may add a library: BOOKS_LIBRARY_ROOTS.
 */
readonly class LibraryRoots extends BaseLibraryRoots
{
    /**
     * @param list<string|null> $configured
     */
    public function __construct(#[Autowire(env: 'csv:BOOKS_LIBRARY_ROOTS')] array $configured)
    {
        parent::__construct($configured, 'BOOKS_LIBRARY_ROOTS');
    }
}
