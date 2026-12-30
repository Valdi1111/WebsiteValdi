<?php

namespace App\BooksBundle\Exception;

use App\CoreBundle\Exception\UserFacingHttpExceptionInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Why a book or a shelf cannot be relinked. The message is for the user.
 */
class RelinkException extends \RuntimeException implements UserFacingHttpExceptionInterface
{
    private function __construct(string $message, private readonly int $statusCode)
    {
        parent::__construct($message);
    }

    public static function onDisk(): self
    {
        return new self('It is on the disk: only what is gone can be relinked. “Check files” looks at it again.', Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public static function unavailable(): self
    {
        return new self('The folder of the library cannot be reached: its disk may not be mounted.', Response::HTTP_SERVICE_UNAVAILABLE);
    }

    public static function notFound(string $message): self
    {
        return new self($message, Response::HTTP_NOT_FOUND);
    }

    public static function conflict(string $message): self
    {
        return new self($message, Response::HTTP_CONFLICT);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function getHeaders(): array
    {
        return [];
    }
}
