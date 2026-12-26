<?php

namespace App\CoreBundle\Exception;

use Symfony\Component\HttpFoundation\Response;

/**
 * A failed message cannot go back to its queue: it cannot be read any more, or the queue is gone. A 409 whose message is
 * shown to the admin, also in production.
 */
class CannotRetryFailedMessageException extends \RuntimeException implements UserFacingHttpExceptionInterface
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('This message cannot be sent back: it can no longer be read, or its queue no longer exists.', 0, $previous);
    }

    public function getStatusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }

    public function getHeaders(): array
    {
        return [];
    }
}
