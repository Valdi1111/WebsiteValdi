<?php

namespace App\Tests\CoreBundle\Service\Logging;

use App\CoreBundle\Service\Logging\UrlCredentialLogProcessor;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The credentials sent in a query string never reach a log, as the HttpClient logs every request URL (channel
 * http_client) and quotes it in its errors.
 */
class UrlCredentialLogProcessorTest extends KernelTestCase
{
    private const string URL = 'https://api.example.test/getGachaLog?authkey_ver=1&authkey=S3cret%2B/%3D%3D&size=20';
    private const string MASKED_URL = 'https://api.example.test/getGachaLog?authkey_ver=1&authkey=***&size=20';

    /**
     * @param array<mixed> $context
     */
    private static function record(string $message, array $context = []): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable(), 'http_client', Level::Info, $message, $context);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function textProvider(): iterable
    {
        yield 'Hoyoverse authkey' => ['Idle timeout reached for "'.self::URL.'".', 'Idle timeout reached for "'.self::MASKED_URL.'".'];
        yield 'first parameter' => ['Request: "GET https://as.example.test/basic?token=S3cret%2Fa"', 'Request: "GET https://as.example.test/basic?token=***"'];
        // The HttpClient leaves these characters as they are in a query string
        yield 'unencoded characters' => ['"https://example.test/?token=S3!$(c)*,;:@/ret&lang=en"', '"https://example.test/?token=***&lang=en"'];
        yield 'name with a prefix' => ['https://example.test/?access_token=S3cret#top', 'https://example.test/?access_token=***#top'];
        yield 'several URLs' => ['https://a.test/?token=S3cret then https://b.test/?x=1&token=S3cret', 'https://a.test/?token=*** then https://b.test/?x=1&token=***'];
        yield 'no credential' => ['GET https://example.test/list?page=2&authkey_ver=1&token_type=u8', 'GET https://example.test/list?page=2&authkey_ver=1&token_type=u8'];
        yield 'not a URL' => ['The token=abc of the form is not valid', 'The token=abc of the form is not valid'];
    }

    #[DataProvider('textProvider')]
    public function testRedact(string $text, string $expected): void
    {
        $this->assertSame($expected, UrlCredentialLogProcessor::redact($text));
    }

    public function testTheMessageAndTheContextAreMasked(): void
    {
        $record = new UrlCredentialLogProcessor()(self::record('Request: "GET '.self::URL.'"', [
            'url' => self::URL,
            'nested' => ['urls' => [self::URL]],
            'http_code' => 200,
        ]));

        $this->assertSame('Request: "GET '.self::MASKED_URL.'"', $record->message);
        $this->assertSame(['url' => self::MASKED_URL, 'nested' => ['urls' => [self::MASKED_URL]], 'http_code' => 200], $record->context);
    }

    public function testEveryLoggerOfTheContainerMasksTheCredentials(): void
    {
        $handler = new TestHandler();
        foreach (['monolog.logger.http_client', 'monolog.logger.messenger', 'logger'] as $id) {
            $logger = static::getContainer()->get($id);
            $this->assertInstanceOf(Logger::class, $logger);
            $logger->pushHandler($handler);
            $logger->info('Request: "GET '.self::URL.'"', ['url' => self::URL]);
            $logger->popHandler();
        }

        $this->assertCount(3, $handler->getRecords());
        foreach ($handler->getRecords() as $record) {
            $this->assertSame('Request: "GET '.self::MASKED_URL.'"', $record->message);
            $this->assertSame(self::MASKED_URL, $record->context['url']);
        }
    }
}
