<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /books: the paths of some .epub files of the library, as "find new" lists them ("/Folder/Title.epub").
 */
readonly class BookAddInput
{
    /**
     * @param list<string> $files
     */
    public function __construct(
        #[Assert\Count(min: 1, max: 5000)]
        #[Assert\All([
            new Assert\NotBlank(),
            new Assert\Regex(pattern: '/\.epub\z/i', message: 'Only .epub files can be added.'),
        ])]
        public array $files = [],
    ) {
    }
}
