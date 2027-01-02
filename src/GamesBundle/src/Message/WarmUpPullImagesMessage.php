<?php

namespace App\GamesBundle\Message;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Make the images of the items of a game that are not there yet (PullImageWarmup).
 */
#[AsMessage('operations_async')]
final readonly class WarmUpPullImagesMessage
{
    /**
     * @param ?string $after the path of the last item that the run before this one did, null for the first run
     */
    public function __construct(
        public string $gameBiz,
        public ?string $after = null,
    ) {
    }
}
