<?php

namespace App\Tests\KurogamesBundle\Model;

use App\KurogamesBundle\Model\ConveneUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ConveneUrlTest extends TestCase
{
    private const string RECORD_ID = 'abcdef0123456789abcdef0123456789';
    private const string QUERY = 'svr_id=6eb2a235b30d05efd77bedb5cf60999e&player_id=600000001&lang=en&gacha_id=100003&gacha_type=1&svr_area=global&record_id='.self::RECORD_ID.'&resources_id=917dfa695d6c6634ee4e972bb9168f6a&platform=PC';
    private const string URL = 'https://aki-gm-resources-oversea.aki-game.net/aki/gacha/index.html#/record?'.self::QUERY;

    public function testParsesTheUrlOfTheGameLog(): void
    {
        $url = ConveneUrl::fromString(self::URL);

        $this->assertSame('aki-gm-resources-oversea.aki-game.net', $url->host);
        $this->assertSame('600000001', $url->playerId);
        $this->assertSame('6eb2a235b30d05efd77bedb5cf60999e', $url->serverId);
        $this->assertSame(self::RECORD_ID, $url->recordId);
        $this->assertSame('917dfa695d6c6634ee4e972bb9168f6a', $url->resourcesId);
        $this->assertSame('en', $url->lang);
        $this->assertSame('global', $url->serverArea);
        $this->assertSame('100003', $url->gachaId);
        $this->assertSame('1', $url->gachaType);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function acceptedUrls(): iterable
    {
        yield 'trailing comma' => [self::URL.','];
        yield 'surrounding whitespace' => ["  \t".self::URL." \r\n"];
        yield 'comma then newline' => [self::URL.",\n"];
        yield 'quoted, as copied from the log' => ['"'.self::URL.'",'];
        yield 'CN host' => ['https://aki-gm-resources.aki-game.com/aki/gacha/index.html#/record?'.self::QUERY];
        yield 'oversea .com host' => ['https://aki-gm-resources-oversea.aki-game.com/aki/gacha/index.html#/record?'.self::QUERY];
        yield 'uppercase host' => ['https://AKI-GM-RESOURCES-OVERSEA.aki-game.net/aki/gacha/index.html#/record?'.self::QUERY];
    }

    #[DataProvider('acceptedUrls')]
    public function testAcceptedUrls(string $input): void
    {
        $url = ConveneUrl::fromString($input);

        $this->assertSame('600000001', $url->playerId);
        $this->assertSame(self::RECORD_ID, $url->recordId);
        $this->assertSame('917dfa695d6c6634ee4e972bb9168f6a', $url->resourcesId);
    }

    public function testOptionalParametersMayBeMissing(): void
    {
        $url = ConveneUrl::fromString('https://aki-gm-resources-oversea.aki-game.net/aki/gacha/index.html#/record?svr_id=abc&player_id=1&record_id=r1&resources_id=p1');

        $this->assertNull($url->lang);
        $this->assertNull($url->serverArea);
        $this->assertNull($url->gachaId);
        $this->assertNull($url->gachaType);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejectedUrls(): iterable
    {
        $base = 'https://aki-gm-resources-oversea.aki-game.net/aki/gacha/index.html';

        yield 'empty' => [''];
        yield 'not a URL' => ['hello '.self::RECORD_ID];
        yield 'http' => ['http://aki-gm-resources-oversea.aki-game.net/aki/gacha/index.html#/record?'.self::QUERY];
        yield 'other host' => ['https://example.com/aki/gacha/index.html#/record?'.self::QUERY];
        yield 'host suffix' => ['https://aki-gm-resources-oversea.aki-game.net.example.com/aki/gacha/index.html#/record?'.self::QUERY];
        yield 'host prefix' => ['https://evil-aki-gm-resources.aki-game.net/aki/gacha/index.html#/record?'.self::QUERY];
        yield 'user info' => ['https://aki-gm-resources.aki-game.net@example.com/aki/gacha/index.html#/record?'.self::QUERY];
        yield 'port' => ['https://aki-gm-resources.aki-game.net:8443/aki/gacha/index.html#/record?'.self::QUERY];
        yield 'other path' => ['https://aki-gm-resources-oversea.aki-game.net/aki/gacha/other.html#/record?'.self::QUERY];
        yield 'other page' => [$base.'#/detail?'.self::QUERY];
        yield 'no fragment' => [$base.'?'.self::QUERY];
        yield 'no record id' => [$base.'#/record?svr_id=abc&player_id=1&resources_id=p1'];
        yield 'no resources id' => [$base.'#/record?svr_id=abc&player_id=1&record_id=r1'];
        yield 'no server id' => [$base.'#/record?player_id=1&record_id=r1&resources_id=p1'];
        yield 'no player id' => [$base.'#/record?svr_id=abc&record_id=r1&resources_id=p1'];
        yield 'player id not numeric' => [$base.'#/record?svr_id=abc&player_id=1x&record_id=r1&resources_id=p1'];
        yield 'array parameter' => [$base.'#/record?svr_id=abc&player_id=1&record_id[]=r1&resources_id=p1'];
        yield 'invalid lang' => [$base.'#/record?svr_id=abc&player_id=1&record_id=r1&resources_id=p1&lang=<script>'];
    }

    #[DataProvider('rejectedUrls')]
    public function testRejectedUrlsNeverQuoteTheInput(string $input): void
    {
        try {
            ConveneUrl::fromString($input);
            $this->fail('The URL must be rejected');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringNotContainsString(self::RECORD_ID, $e->getMessage());
            $this->assertStringNotContainsString('r1', $e->getMessage());
        }
    }

    public function testTheRecordIdIsNeverPrinted(): void
    {
        $url = ConveneUrl::fromString(self::URL);

        $string = (string) $url;
        $this->assertStringNotContainsString(self::RECORD_ID, $string);
        $this->assertSame(
            'https://aki-gm-resources-oversea.aki-game.net/aki/gacha/index.html#/record?svr_id=6eb2a235b30d05efd77bedb5cf60999e&player_id=600000001&lang=en&gacha_id=100003&gacha_type=1&svr_area=global&record_id=%2A%2A%2A&resources_id=917dfa695d6c6634ee4e972bb9168f6a',
            $string,
        );

        $this->assertStringNotContainsString(self::RECORD_ID, print_r($url, true));
        ob_start();
        var_dump($url);
        $this->assertStringNotContainsString(self::RECORD_ID, (string) ob_get_clean());
    }
}
