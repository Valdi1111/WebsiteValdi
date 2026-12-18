<?php

namespace App\KurogamesBundle\Exception;

use Symfony\Component\HttpFoundation\Response;

/**
 * Kuro could not be reached or did not answer properly: no network, timeout, HTTP 5xx/429, unreadable body,
 * maintenance (code 999 or a message containing "维护"), or launcher data still not ready after the retries.
 *
 * It says nothing about the account tokens: callers keep the account state (no token_refresh_failed) and try
 * again later.
 */
class KurogamesUnavailableException extends KurogamesException
{
    public const int CODE_MAINTENANCE = 999;

    public function __construct(
        string $message = 'Kuro Games could not be reached. Please try again later.',
        ?int $apiCode = null,
    ) {
        parent::__construct($message, $apiCode, Response::HTTP_BAD_GATEWAY);
    }

    public static function isUnavailableStatus(int $statusCode): bool
    {
        return $statusCode >= 500 || Response::HTTP_TOO_MANY_REQUESTS === $statusCode;
    }
}
