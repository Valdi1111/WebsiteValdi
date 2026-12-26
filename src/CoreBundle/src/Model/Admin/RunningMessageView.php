<?php

namespace App\CoreBundle\Model\Admin;

/**
 * A message that a worker is handling, as the background jobs admin page sees it. Never its content, as in
 * FailedMessageView.
 */
final readonly class RunningMessageView
{
    /**
     * @param string $messageClass MessageDecodingFailedException when the site cannot read the message, for example
     *                             because the last deploy removed its class
     */
    public function __construct(
        public string $messageClass,
        public \DateTimeImmutable $startedAt,
    ) {
    }
}
