<?php

namespace App\GamesBundle\Messenger;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Transport of a task message: the one of its #[AsMessage], for the schedules and for the commands that run a task.
 */
final class MessageTransport
{
    public static function of(object $message, string $default): string
    {
        foreach (new \ReflectionClass($message)->getAttributes(AsMessage::class) as $attribute) {
            $transport = $attribute->newInstance()->transport;
            if (\is_string($transport)) {
                return $transport;
            }
            if (\is_array($transport) && $transport !== []) {
                return (string) reset($transport);
            }
        }

        return $default;
    }
}
