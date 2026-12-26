<?php

namespace App\Tests\CoreBundle\Mercure;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * The hub of config/packages/mercure.yaml, as the publishers get it: short timeouts (a hub that hangs must not hold a
 * web request or a worker), and a token the hub accepts.
 */
class HubConfigurationTest extends KernelTestCase
{
    public function testThePublishersGiveUpAfterAFewSeconds(): void
    {
        $sent = null;
        self::getContainer()->set('http_client.transport', new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent = ['url' => $url, 'options' => $options];

            return new MockResponse('urn:uuid:1');
        }));

        self::getContainer()->get(HubInterface::class)->publish(new Update('https://books.valdi.ovh/libraries/1/all', '{}', true));

        self::assertSame($_SERVER['MERCURE_URL'], $sent['url']);
        self::assertSame(2.0, (float) $sent['options']['timeout']);
        self::assertSame(3.0, (float) $sent['options']['max_duration']);
        [$token] = array_values(preg_filter('/^Authorization: Bearer /', '', $sent['options']['headers']));
        [$header, $claims] = array_map(static fn (string $part): array => json_decode(base64_decode(strtr($part, '-_', '+/')), true, 512, JSON_THROW_ON_ERROR), array_slice(explode('.', $token), 0, 2));
        self::assertSame('at+jwt', $header['typ']);
        self::assertSame('https://'.self::getContainer()->getParameter('domain_name'), $claims['iss']);
        self::assertSame([['match' => '*']], $claims['authorization_details'][0]['topics']);
    }
}
