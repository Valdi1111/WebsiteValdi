<?php

namespace App\KurogamesBundle\Exception;

use Symfony\Component\HttpFoundation\Response;

/**
 * Kuro refused the token (SDK "codes" 20000, "Invalid login status"): the account must log in again.
 */
class KurogamesAuthException extends KurogamesException
{
    public const int CODE_INVALID_LOGIN_STATUS = 20000;

    public function __construct(
        string $message = 'The Kuro Games login is no longer valid. Please log in again.',
        ?int $apiCode = self::CODE_INVALID_LOGIN_STATUS,
        int $statusCode = Response::HTTP_CONFLICT,
    ) {
        parent::__construct($message, $apiCode, $statusCode);
    }
}
