<?php

namespace App\Tests\ElementagamesBundle\Fixtures;

use App\ElementagamesBundle\Service\Sdk\ElementaEnvelopeCipher;
use App\ElementagamesBundle\Service\Sdk\ElementaSdkClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Plays the Elementa login server behind a MockHttpClient, with its own P-256 key pair.
 *
 * Each request is opened as the real server does: the AES key is derived from the `Lys-Client-Pub` header and the
 * server private key, the body is decrypted and recorded. Queued answers are then sent back with their `data` field
 * encrypted with that same key, so the client under test goes through the whole envelope both ways.
 */
final class FakeElementaServer
{
    public const string BASE_URI = 'https://login.elementagames.com';

    /** Server public key (SPKI DER, base64) to give to the cipher under test */
    public readonly string $publicKey;

    /**
     * Requests received, in order.
     *
     * @var list<array{method: string, url: string, headers: array<string, string>, body: string, payload: array<string, mixed>, key: string}>
     */
    public array $requests = [];

    private \OpenSSLAsymmetricKey $privateKey;

    /** @var list<\Closure(string): MockResponse> answers by request key */
    private array $answers = [];

    public function __construct()
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        \assert($key instanceof \OpenSSLAsymmetricKey);
        $this->privateKey = $key;

        $details = openssl_pkey_get_details($key);
        \assert(is_array($details));
        $this->publicKey = ElementaEnvelopeCipher::spkiFromPem($details['key']);
    }

    public function cipher(): ElementaEnvelopeCipher
    {
        return new ElementaEnvelopeCipher($this->publicKey);
    }

    public function httpClient(): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $headers = [];
            foreach ($options['normalized_headers'] ?? [] as $name => $lines) {
                $headers[$name] = substr((string) $lines[0], strlen($name) + 2);
            }
            $body = is_string($options['body'] ?? null) ? $options['body'] : '';

            // The server side of the key agreement: client public key of the header + server private key
            $key = ElementaEnvelopeCipher::deriveKey(ElementaEnvelopeCipher::publicKeyFromSpki($headers['lys-client-pub'] ?? ''), $this->privateKey);
            $payload = json_decode($this->cipher()->open($body, $key), true, 512, JSON_THROW_ON_ERROR);

            $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body, 'payload' => $payload, 'key' => $key];

            $answer = array_shift($this->answers);
            if ($answer === null) {
                throw new \LogicException(sprintf('Unexpected request to %s: no answer queued.', $url));
            }

            return $answer($key);
        }, self::BASE_URI);
    }

    public function client(): ElementaSdkClient
    {
        return new ElementaSdkClient($this->httpClient(), $this->cipher());
    }

    /**
     * Queues an answer whose `data` (or `ret`) field is encrypted with the key of the request, as the server does.
     *
     * @param array<string, mixed>|null $data
     */
    public function answer(int $code, ?array $data = null, string $field = 'data', string $message = 'success'): self
    {
        $this->answers[] = static function (string $key) use ($code, $data, $field, $message): MockResponse {
            $answer = ['code' => $code, 'message' => $message];
            if ($data !== null) {
                $answer[$field] = ElementaEnvelopeCipher::encrypt(json_encode($data, JSON_THROW_ON_ERROR), $key);
            }

            return new MockResponse(json_encode($answer, JSON_THROW_ON_ERROR));
        };

        return $this;
    }

    /**
     * Queues an answer sent as it is (plain JSON fields, HTTP errors, transport errors).
     */
    public function respond(MockResponse $response): self
    {
        $this->answers[] = static fn (string $key): MockResponse => $response;

        return $this;
    }

    /**
     * Queues an answer built from the request key (e.g. data encrypted with another key).
     *
     * @param \Closure(string): MockResponse $answer
     */
    public function respondWith(\Closure $answer): self
    {
        $this->answers[] = $answer;

        return $this;
    }

    /**
     * Answer data of a successful login or session read.
     *
     * @return array<string, mixed>
     */
    public static function sessionData(
        string $channelToken = 'channel-token-1',
        string $heiToken = 'hei-token-1',
        string $passportId = '880000000001',
        int $expireTimeMs = 1_798_675_200_000,
    ): array {
        return [
            'channelToken' => $channelToken,
            'heiToken' => $heiToken,
            'passportId' => $passportId,
            'sdkUid' => 'sdk-uid-1',
            'expireTime' => $expireTimeMs,
        ];
    }
}
