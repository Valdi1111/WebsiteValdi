<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /books: the path of an .epub file of the library, as "find new" lists it ("/Folder/Title.epub"). The
 * server reads the metadata from the file itself.
 */
readonly class BookAddInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 255)]
        #[Assert\Regex(pattern: '/\.epub\z/i', message: 'Only .epub files can be added.')]
        public string $url = '',
    ) {
    }
}
