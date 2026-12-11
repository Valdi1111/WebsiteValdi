<?php

namespace App\AnimeBundle\Exception;

use App\CoreBundle\Exception\UserFacingHttpExceptionInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * An HTTP error of the anime API whose message is shown to the user, also in production (where the message of a
 * plain HttpException is replaced by the status text).
 */
class AnimeUserFacingException extends \RuntimeException implements UserFacingHttpExceptionInterface
{
    public function __construct(string $message, private readonly int $statusCode, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function conflict(string $message, ?\Throwable $previous = null): self
    {
        return new self($message, Response::HTTP_CONFLICT, $previous);
    }

    public static function badRequest(string $message, ?\Throwable $previous = null): self
    {
        return new self($message, Response::HTTP_BAD_REQUEST, $previous);
    }

    public static function badGateway(string $message, ?\Throwable $previous = null): self
    {
        return new self($message, Response::HTTP_BAD_GATEWAY, $previous);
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
