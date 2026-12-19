<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * POST …/editor/backup/restore: the files of the .bak to restore (paths of the .bak), or all: true for the whole
 * book (the files only in the working copy are deleted too). One or the other.
 */
final readonly class EditorRestoreInput
{
    public function __construct(
        /** @var list<string> */
        #[Assert\Count(max: 10000)]
        #[Assert\All([new Assert\NotBlank(), new Assert\Type('string'), new Assert\Length(max: 4096)])]
        public array $paths = [],
        public bool  $all = false,
    ) {
    }

    #[Assert\IsTrue(message: 'Give the paths of the files to restore, or "all" for the whole book: one or the other.')]
    public function isPathsOrAll(): bool
    {
        return $this->all xor $this->paths !== [];
    }
}
