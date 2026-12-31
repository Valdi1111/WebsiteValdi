<?php

namespace App\CoreBundle\Exception;

use Symfony\Component\HttpFoundation\Response;

/**
 * A match, a cover or a request to MangaBaka that did not work. The message is shown to the user.
 */
class MetadataException extends \RuntimeException implements UserFacingHttpExceptionInterface
{
    private function __construct(string $message, private readonly int $statusCode, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /**
     * MangaBaka does not answer, or not with what it should.
     */
    public static function unavailable(string $message, ?\Throwable $previous = null): self
    {
        return new self($message, Response::HTTP_SERVICE_UNAVAILABLE, $previous);
    }

    public static function notFound(string $message): self
    {
        return new self($message, Response::HTTP_NOT_FOUND);
    }

    /**
     * What the user sent cannot be used.
     */
    public static function invalid(string $message, ?\Throwable $previous = null): self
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
