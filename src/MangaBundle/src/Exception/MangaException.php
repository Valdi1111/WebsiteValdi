<?php

namespace App\MangaBundle\Exception;

use App\CoreBundle\Exception\UserFacingHttpExceptionInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Something that is not there (the folder of a library, a part, a page), or that cannot be read or written. The message
 * is shown to the user, so it never holds an absolute path of the server.
 */
class MangaException extends \RuntimeException implements UserFacingHttpExceptionInterface
{
    private function __construct(string $message, private readonly int $statusCode, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function unavailable(): self
    {
        return new self('The folder of the library cannot be reached: its disk may not be mounted.', Response::HTTP_SERVICE_UNAVAILABLE);
    }

    public static function notFound(string $message): self
    {
        return new self($message, Response::HTTP_NOT_FOUND);
    }

    public static function unreadable(string $message, ?\Throwable $previous = null): self
    {
        return new self($message, Response::HTTP_UNPROCESSABLE_ENTITY, $previous);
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
