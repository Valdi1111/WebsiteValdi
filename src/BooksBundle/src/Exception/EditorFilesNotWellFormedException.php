<?php

namespace App\BooksBundle\Exception;

/**
 * A rename was refused: files whose references it must change are not well-formed (README §6.10), so their links
 * cannot be found and changed safely. The controller answers 422 with the list.
 */
class EditorFilesNotWellFormedException extends EditorException
{
    /**
     * @param list<array{path: string, line: ?int, message: string}> $files
     */
    public function __construct(private readonly array $files)
    {
        parent::__construct(sprintf(
            '%d file(s) to change are not well-formed: fix them first (%s).',
            count($files),
            implode(', ', array_map(static fn (array $file): string => $file['path'], array_slice($files, 0, 3))) . (count($files) > 3 ? '…' : ''),
        ));
    }

    /**
     * @return list<array{path: string, line: ?int, message: string}>
     */
    public function getFiles(): array
    {
        return $this->files;
    }
}
