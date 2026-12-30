<?php

namespace App\AnimeBundle\Exception;

use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * The list of a tracker could not be read. The admins see the message, in the panel of the operations.
 */
class CacheRefreshException extends \RuntimeException
{
    /**
     * @param string $tracker its name for the users: "MyAnimeList"
     */
    public function __construct(string $tracker, \Throwable $e)
    {
        parent::__construct($e instanceof TransportExceptionInterface ? "$tracker does not answer: try again later." : $e->getMessage(), 0, $e);
    }
}
