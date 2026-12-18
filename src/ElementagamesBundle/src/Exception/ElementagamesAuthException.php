<?php

namespace App\ElementagamesBundle\Exception;

use Symfony\Component\HttpFoundation\Response;

/**
 * Elementa refused the stored session (channelToken / heiToken): the account must log in again.
 */
class ElementagamesAuthException extends ElementagamesApiException
{
    public function __construct(
        string $message = 'The Elementa Games session is no longer valid, please log in again.',
        ?int $apiCode = null,
        int $statusCode = Response::HTTP_CONFLICT,
    ) {
        parent::__construct($message, $apiCode, $statusCode);
    }
}
