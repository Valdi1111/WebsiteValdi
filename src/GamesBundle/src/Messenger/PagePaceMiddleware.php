<?php

namespace App\GamesBundle\Messenger;

use App\GamesBundle\Message\PacedMessageInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\Attribute\AsMessageMiddleware;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Gives each PacedMessageInterface message the next free moment of its key, when it is queued.
 *
 * The message waits in the queue. The "rate_limiter" option of a transport makes the worker wait instead, and one worker
 * reads the pulls of every provider: during the first import of a player nobody else got a page.
 */
#[AsMessageMiddleware('*')]
final class PagePaceMiddleware implements MiddlewareInterface
{
    public function __construct(
        #[Target('games_page_pace')]
        private readonly RateLimiterFactoryInterface $limiterFactory,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $message = $envelope->getMessage();
        // Not a message that a worker has received, nor one that already has its delay (a lock to wait for)
        if ($message instanceof PacedMessageInterface && $envelope->all(ReceivedStamp::class) === [] && $envelope->all(DelayStamp::class) === []) {
            $seconds = $this->limiterFactory->create($message::getPaceKey())->reserve()->getWaitDuration();
            if ($seconds > 0) {
                $envelope = $envelope->with(new DelayStamp((int) ceil($seconds * 1000)));
            }
        }

        return $stack->next()->handle($envelope, $stack);
    }
}
