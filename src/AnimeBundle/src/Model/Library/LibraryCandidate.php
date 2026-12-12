<?php

namespace App\AnimeBundle\Model\Library;

/**
 * A file with no record that can be the file of a download: computed from the download's provider originals with
 * $offset, the name is exactly this one.
 */
readonly class LibraryCandidate
{
    public function __construct(
        public Library $library,
        public string $folder,
        public string $file,
        public int    $offset,
        public int    $size,
        public int    $mtime,
        /** Explained by the series proposal (see LibraryCheckSeries::$relink) */
        public bool   $proposed = false,
        /** Named as a part of a film in parts ("<name>_part<N>"), offset 0 */
        public bool   $parts = false,
    ) {
    }

    public function withProposed(bool $proposed): self
    {
        return new self($this->library, $this->folder, $this->file, $this->offset, $this->size, $this->mtime, $proposed, $this->parts);
    }

    /**
     * @return array{library: string, folder: string, file: string, offset: int, size: int, mtime: string, proposed: bool, parts: bool}
     */
    public function toArray(): array
    {
        return [
            'library' => $this->library->value,
            'folder' => $this->folder,
            'file' => $this->file,
            'offset' => $this->offset,
            'size' => $this->size,
            'mtime' => new \DateTimeImmutable('@' . $this->mtime)->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format(\DATE_ATOM),
            'proposed' => $this->proposed,
            'parts' => $this->parts,
        ];
    }
}
