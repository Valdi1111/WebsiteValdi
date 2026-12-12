<?php

namespace App\BooksBundle\Model\Api;

/**
 * POST …/editor/save: overwrite = true saves even when the .epub changed on disk since it was opened (the user chose
 * to keep the editor's version).
 */
final readonly class EditorSaveInput
{
    public function __construct(
        public bool $overwrite = false,
    ) {
    }
}
