<?php

namespace App\ElementagamesBundle\Exception;

use Symfony\Component\HttpFoundation\Response;

/**
 * Elementa could not be reached or answered with a server error (network, DNS, timeout, HTTP 5xx/429, a body that
 * is not JSON or cannot be decrypted). Not a problem of the account: scheduled tasks keep its state and try again.
 */
class ElementagamesUnavailableException extends ElementagamesApiException
{
    public function __construct(string $message = 'Elementa Games could not be reached, please try again later.')
    {
        parent::__construct($message, null, Response::HTTP_BAD_GATEWAY);
    }
}
