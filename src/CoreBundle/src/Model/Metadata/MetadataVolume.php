<?php

namespace App\CoreBundle\Model\Metadata;

/**
 * What MangaBaka says of an English volume.
 */
final readonly class MetadataVolume
{
    public function __construct(
        public float   $number,
        /** "2021-11-09" */
        public ?string $date = null,
        public ?string $description = null,
        public ?string $isbn = null,
    ) {
    }

    /**
     * The paper and the digital volume are two rows: the first date counts, and the first text and ISBN there are.
     */
    public function with(self $other): self
    {
        return new self(
            $this->number,
            $this->date === null || $other->date === null ? $this->date ?? $other->date : min($this->date, $other->date),
            $this->description ?? $other->description,
            $this->isbn ?? $other->isbn,
        );
    }
}
