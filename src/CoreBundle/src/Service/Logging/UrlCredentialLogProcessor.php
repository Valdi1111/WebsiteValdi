<?php

namespace App\CoreBundle\Service\Logging;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;

/**
 * Masks the credentials in the query string of the URLs, in every log record: "?lang=en&token=abc" becomes
 * "?lang=en&token=***". A credential is a parameter whose name ends with "authkey" (Hoyoverse) or "token" (Gryphline):
 * add the name here when a request sends another one.
 *
 * The HttpClient logs each request with its URL (channel http_client, level info), and the workers write that level to
 * their log files (-vv). Its errors quote the URL too: a message built from one goes through redact(), because it is
 * also stored with the failed Messenger message and can be shown to the user. Strings only: the formatters write the
 * message of an exception object and of its previous ones, so do not attach an HttpClient error as previous exception
 * when its URL holds a credential.
 */
#[AsMonologProcessor]
final class UrlCredentialLogProcessor
{
    private const string PATTERN = '/([?&][\w-]*(?:authkey|token)=)[^&#\s"<>]+/i';

    public function __invoke(LogRecord $record): LogRecord
    {
        $message = self::redact($record->message);
        $context = $record->context;
        array_walk_recursive($context, static function (mixed &$value): void {
            if (is_string($value)) {
                $value = self::redact($value);
            }
        });
        if ($message === $record->message && $context === $record->context) {
            return $record;
        }

        return $record->with(message: $message, context: $context);
    }

    public static function redact(string $text): string
    {
        // Null on a PCRE error: the text is then lost rather than logged with a credential
        return (string) preg_replace(self::PATTERN, '$1***', $text);
    }
}
