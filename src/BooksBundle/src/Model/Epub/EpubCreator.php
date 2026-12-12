<?php

namespace App\BooksBundle\Model\Epub;

/**
 * A dc:creator or dc:contributor of the package document, with its MARC relator role ("aut", "ill", "trl", "edt"...)
 * when the file gives one (EPUB 3 "role" refinement or EPUB 2 opf:role).
 */
readonly class EpubCreator
{
    public function __construct(
        public string  $name,
        public ?string $role = null,
        public ?string $fileAs = null,
        /** From dc:contributor rather than dc:creator: never counted as an author */
        public bool    $contributor = false,
    ) {
    }

    /**
     * @return array{name: string, role: ?string, file_as: ?string, kind: 'creator'|'contributor'}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'role' => $this->role, 'file_as' => $this->fileAs, 'kind' => $this->contributor ? 'contributor' : 'creator'];
    }
}
