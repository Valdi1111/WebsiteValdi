<?php

namespace App\CoreBundle\Exception;

use Symfony\Component\HttpFoundation\Response;

/**
 * A request the file manager refuses: a path or a name it does not accept, a name already in use, something missing. The message is shown to
 * the user, also in production, so it never holds an absolute path of the server.
 */
class FileManagerException extends \RuntimeException implements UserFacingHttpExceptionInterface
{
    public function __construct(string $message, private readonly int $statusCode, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function badRequest(string $message, ?\Throwable $previous = null): self
    {
        return new self($message, Response::HTTP_BAD_REQUEST, $previous);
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
