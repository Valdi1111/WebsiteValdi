<?php

namespace App\Tests\ElementagamesBundle\Service\Sdk;

use App\ElementagamesBundle\Service\Sdk\ElementaEnvelopeCipher;
use App\Tests\ElementagamesBundle\Fixtures\FakeElementaServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Request envelope of the Elementa login API: ECDH P-256 + SHA-256 key, AES-256-GCM, base64(iv || ciphertext || tag).
 * The test plays the server with its own key pair, as the real server does with the key embedded in the SDK.
 */
class ElementaEnvelopeCipherTest extends TestCase
{
    private static function serverPrivateKey(): \OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);

        return $key;
    }

    private static function spkiOf(\OpenSSLAsymmetricKey $key): string
    {
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);

        return ElementaEnvelopeCipher::spkiFromPem($details['key']);
    }

    public function testTheServerOpensTheBodyWithTheKeyAgreedFromTheClientPublicKey(): void
    {
        $serverKey = self::serverPrivateKey();
        $cipher = new ElementaEnvelopeCipher(self::spkiOf($serverKey));
        $payload = ['appId' => 'silver', 'extraParams' => '{"account":"user@example.com","password":"p@ss/wörd"}'];

        $sealed = $cipher->seal($payload);

        $serverSideKey = ElementaEnvelopeCipher::deriveKey(ElementaEnvelopeCipher::publicKeyFromSpki($sealed->clientPublicKey), $serverKey);
        self::assertSame($sealed->key, $serverSideKey, 'Both sides derive the same AES key');
        self::assertSame(32, strlen($sealed->key), 'AES-256 key');
        self::assertSame($payload, json_decode($cipher->open($sealed->body, $serverSideKey), true));
        // Slashes and non-ASCII characters are sent as they are, as the browser SDK does (JSON.stringify)
        self::assertStringContainsString('p@ss/wörd', $cipher->open($sealed->body, $serverSideKey));
        self::assertStringNotContainsString('user@example.com', (string) base64_decode($sealed->body), 'The body is encrypted');
    }

    public function testTheBodyUsesTheGcmLayoutIvCiphertextTag(): void
    {
        $serverKey = self::serverPrivateKey();
        $sealed = (new ElementaEnvelopeCipher(self::spkiOf($serverKey)))->seal(['a' => 1]);

        $raw = base64_decode($sealed->body, true);
        self::assertIsString($raw);
        $plaintext = '{"a":1}';
        self::assertSame(12 + strlen($plaintext) + 16, strlen($raw), '12-byte iv, ciphertext as long as the JSON, 16-byte tag');

        $iv = substr($raw, 0, 12);
        $tag = substr($raw, -16);
        $ciphertext = substr($raw, 12, -16);
        self::assertSame($plaintext, openssl_decrypt($ciphertext, 'aes-256-gcm', $sealed->key, OPENSSL_RAW_DATA, $iv, $tag));
    }

    public function testEveryRequestUsesAFreshClientKeyPair(): void
    {
        $cipher = new ElementaEnvelopeCipher(self::spkiOf(self::serverPrivateKey()));

        $first = $cipher->seal(['a' => 1]);
        $second = $cipher->seal(['a' => 1]);

        self::assertNotSame($first->clientPublicKey, $second->clientPublicKey);
        self::assertNotSame($first->key, $second->key);
        self::assertNotSame($first->body, $second->body);
    }

    public function testTheClientPublicKeyIsASpkiP256Key(): void
    {
        $sealed = (new ElementaEnvelopeCipher(self::spkiOf(self::serverPrivateKey())))->seal([]);

        self::assertMatchesRegularExpression('#^[A-Za-z0-9+/]+={0,2}$#', $sealed->clientPublicKey, 'Base64 without PEM armour nor line breaks');
        $details = openssl_pkey_get_details(ElementaEnvelopeCipher::publicKeyFromSpki($sealed->clientPublicKey));
        self::assertIsArray($details);
        self::assertSame(OPENSSL_KEYTYPE_EC, $details['type']);
        self::assertSame('prime256v1', $details['ec']['curve_name']);
    }

    public function testTheEmbeddedServerKeyIsAP256PublicKey(): void
    {
        $details = openssl_pkey_get_details(ElementaEnvelopeCipher::publicKeyFromSpki(ElementaEnvelopeCipher::SERVER_PUBLIC_KEY));

        self::assertIsArray($details);
        self::assertSame('prime256v1', $details['ec']['curve_name']);
        // The default constructor seals with it
        self::assertNotSame('', (new ElementaEnvelopeCipher())->seal(['a' => 1])->body);
    }

    public function testOpenReadsWhatTheServerEncrypts(): void
    {
        $key = random_bytes(32);

        self::assertSame('{"code":0}', (new ElementaEnvelopeCipher())->open(ElementaEnvelopeCipher::encrypt('{"code":0}', $key), $key));
    }

    public function testOpenAcceptsUnpaddedBase64(): void
    {
        $key = random_bytes(32);
        // 12 + 3 + 16 = 31 bytes: the base64 ends with "==", which some servers leave out
        $envelope = ElementaEnvelopeCipher::encrypt('[1]', $key);
        self::assertStringEndsWith('==', $envelope);

        self::assertSame('[1]', (new ElementaEnvelopeCipher())->open(rtrim($envelope, '='), $key));
    }

    public function testOpenRefusesAnotherKey(): void
    {
        $envelope = ElementaEnvelopeCipher::encrypt('{"secret":true}', random_bytes(32));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('could not be decrypted');
        (new ElementaEnvelopeCipher())->open($envelope, random_bytes(32));
    }

    public function testOpenRefusesATamperedCiphertext(): void
    {
        $key = random_bytes(32);
        $raw = (string) base64_decode(ElementaEnvelopeCipher::encrypt('{"channelToken":"abc"}', $key), true);
        $raw[14] = $raw[14] ^ "\x01";

        $this->expectException(\RuntimeException::class);
        (new ElementaEnvelopeCipher())->open(base64_encode($raw), $key);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideNotEnvelopes(): iterable
    {
        yield 'plain JSON' => ['{"channelToken":"abc"}'];
        yield 'too short for iv and tag' => [base64_encode(random_bytes(28))];
        yield 'empty' => [''];
    }

    #[DataProvider('provideNotEnvelopes')]
    public function testOpenRefusesWhatIsNotAnEnvelope(string $value): void
    {
        $this->expectException(\RuntimeException::class);
        (new ElementaEnvelopeCipher())->open($value, random_bytes(32));
    }

    public function testSpkiFromPemStripsTheArmourAndLineBreaks(): void
    {
        $server = new FakeElementaServer();
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split($server->publicKey, 64, "\n") . "-----END PUBLIC KEY-----\n";

        self::assertSame($server->publicKey, ElementaEnvelopeCipher::spkiFromPem($pem));
    }

    public function testAnInvalidPublicKeyIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        ElementaEnvelopeCipher::publicKeyFromSpki('bm90IGEga2V5');
    }
}
