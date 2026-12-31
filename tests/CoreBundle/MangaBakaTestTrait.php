<?php

namespace App\Tests\CoreBundle;

use App\CoreBundle\Service\Metadata\MangaBakaClient;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The answers of MangaBaka, for a TestCase that sets the clock. The fixtures are cut down from real answers.
 */
trait MangaBakaTestTrait
{
    private MockClock $clock;

    /** @var array<string, list<MockResponse>|MockResponse> by the start of the path, or of the address of an image: the longest one counts */
    private array $answers = [];

    /** @var array<string, \Closure> what somebody else saves while a site answers, by the start of the path */
    private array $meanwhile = [];

    /** @var list<\Closure> what is in the database, but not yet in the rows that were read before */
    private array $saved = [];

    /** @var list<string> what was asked, without the address of MangaBaka */
    private array $asked = [];

    private static function fixture(string $name): MockResponse
    {
        return new MockResponse((string) file_get_contents(__DIR__ . '/Fixtures/mangabaka/' . $name));
    }

    /**
     * An image of MangaBaka.
     */
    private static function image(string $text = 'cover'): MockResponse
    {
        return new MockResponse(TestImages::content($text, 72, 97), ['response_headers' => ['content-type' => 'image/jpeg']]);
    }

    private function client(): MangaBakaClient
    {
        return new MangaBakaClient(new MockHttpClient(function (string $method, string $url): MockResponse {
            $path = str_replace('https://api.mangabaka.org', '', $url);
            $this->asked[] = $path;
            $this->saveMeanwhile($path);
            $keys = array_filter(array_keys($this->answers), static fn (string $start): bool => str_starts_with($path, $start));
            // "/v1/series/1/works" before "/v1/series/1"
            usort($keys, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
            $key = $keys[0] ?? $this->fail("A request more than expected: $path");
            if (is_array($this->answers[$key])) {
                return array_shift($this->answers[$key]) ?? $this->fail("Asked once more than expected: $path");
            }

            return clone $this->answers[$key];
        }, 'https://api.mangabaka.org'), $this->clock, new RequestStack());
    }

    private function saveMeanwhile(string $path): void
    {
        foreach ($this->meanwhile as $start => $change) {
            if (str_starts_with($path, $start)) {
                $this->saved[] = $change;
                unset($this->meanwhile[$start]);
            }
        }
    }
}
