<?php

namespace App\AnimeBundle\Exception;

/**
 * A library fix (Relink, removed mark) was not applied: its preview changed since it was shown, or it has errors.
 * Carries the new preview, answered with 409 so that the page can show it.
 */
class LibraryFixConflictException extends \RuntimeException
{
    /**
     * @param array<string, mixed> $preview the new preview (toArray() of the plan)
     */
    public function __construct(string $message, private readonly array $preview)
    {
        parent::__construct($message);
    }

    /**
     * @return array<string, mixed>
     */
    public function getPreview(): array
    {
        return $this->preview;
    }
}
