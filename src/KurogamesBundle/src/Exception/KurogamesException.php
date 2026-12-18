<?php

namespace App\KurogamesBundle\Exception;

use App\CoreBundle\Exception\UserFacingHttpExceptionInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Error returned by (or while calling) the Kuro SDK, the launcher API or the convene record API.
 *
 * Messages are user-facing and never contain tokens, passwords, record ids nor response bodies: only the numeric
 * status of the API is kept (getApiCode()), and no transport exception is chained (its message quotes the request).
 */
class KurogamesException extends \RuntimeException implements UserFacingHttpExceptionInterface
{
    public function __construct(
        string $message = 'Kuro Games request failed.',
        private readonly ?int $apiCode = null,
        private readonly int $statusCode = Response::HTTP_UNPROCESSABLE_ENTITY,
    ) {
        parent::__construct($message, $apiCode ?? 0);
    }

    /**
     * Status returned by the API ("codes" of the SDK, "code" of the launcher and of the convene records), if any.
     */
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
