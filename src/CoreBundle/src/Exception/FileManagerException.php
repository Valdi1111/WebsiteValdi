<?php

namespace App\CoreBundle\Exception;

use Symfony\Component\HttpFoundation\Response;

/**
 * A request the file manager refuses: a path or a name it does not accept, a name already in use, something missing,
 * the root folder itself out of reach. The message is shown to the user, also in production, so it never holds an
 * absolute path of the server.
 */
class FileManagerException extends \RuntimeException implements UserFacingHttpExceptionInterface
{
    /**
     * @param array<string, string> $headers of the answer
     */
    public function __construct(string $message, private readonly int $statusCode, ?\Throwable $previous = null, private readonly array $headers = [])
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

    /**
     * Nothing can be done in this file manager for now, whatever the path: the pages stop an action on many files at
     * this status.
     */
    public static function unavailable(string $message): self
    {
        return new self($message, Response::HTTP_SERVICE_UNAVAILABLE);
    }

    /**
     * The server has too much to do right now: the page asks again after $seconds.
     */
    public static function busy(string $message, int $seconds): self
    {
        return new self($message, Response::HTTP_SERVICE_UNAVAILABLE, headers: ['Retry-After' => (string) $seconds]);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function getHeaders(): array
    {
        return $this->headers;
    }
}
