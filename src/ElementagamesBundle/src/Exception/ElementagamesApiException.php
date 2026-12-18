<?php

namespace App\ElementagamesBundle\Exception;

use App\CoreBundle\Exception\UserFacingHttpExceptionInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Error returned by (or while calling) the Elementa Games services.
 *
 * Messages are user-facing and never contain request bodies: passwords and tokens travel in them, so the original
 * transport exception is deliberately not chained.
 */
class ElementagamesApiException extends \RuntimeException implements UserFacingHttpExceptionInterface
{
    public function __construct(
        string $message = 'Elementa Games request failed.',
        private readonly ?int $apiCode = null,
        private readonly int $statusCode = Response::HTTP_UNPROCESSABLE_ENTITY,
    ) {
        parent::__construct($message, $apiCode ?? 0);
    }

    public function getApiCode(): ?int
    {
        return $this->apiCode;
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
