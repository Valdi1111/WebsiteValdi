<?php

namespace App\AnimeBundle\Model\Library;

/**
 * An error or a warning of a library fix preview (Relink, removed mark): a stable code and a message for the user.
 */
readonly class LibraryFixIssue
{
    public function __construct(
        public string $code,
        public string $message,
    ) {
    }

    /**
     * @return array{code: string, message: string}
     */
    public function toArray(): array
    {
        return ['code' => $this->code, 'message' => $this->message];
    }

    /**
     * @param list<self> $issues
     * @return list<array{code: string, message: string}>
     */
    public static function listToArray(array $issues): array
    {
        return array_map(static fn(self $issue): array => $issue->toArray(), $issues);
    }
}
