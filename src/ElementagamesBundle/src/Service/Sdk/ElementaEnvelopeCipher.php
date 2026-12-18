<?php

namespace App\ElementagamesBundle\Service\Sdk;

use App\ElementagamesBundle\Model\Sdk\SealedRequest;

/**
 * Request envelope of the Elementa login API (login.elementagames.com/v3), as built by the official web SDK.
 *
 * Every request uses a fresh P-256 client key pair: the AES-256-GCM key is SHA-256 of the ECDH shared secret between
 * that key and the fixed server public key. The body is base64(iv(12) || ciphertext || tag(16)) and the client public
 * key travels in the `Lys-Client-Pub` header (SPKI DER, base64). The encrypted `data` / `ret` fields of the answer
 * use the same key and layout.
 */
class ElementaEnvelopeCipher
{
    /**
     * Server public key (SPKI DER, base64) embedded in the official login SDK.
     */
    public const string SERVER_PUBLIC_KEY = 'MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEXuQV2Y7pkxj3n/YklieUeUcXjDXMYTyRinUnn30TkS5n9Y3k6KYhBMlUSEeJCIPqgl4VHYLYjy+FTCA+xtThJw==';

    private const string CIPHER = 'aes-256-gcm';
    private const int IV_LENGTH = 12;
    private const int TAG_LENGTH = 16;

    /**
     * @param string $serverPublicKey SPKI DER in base64; tests pass their own key to play the server
     */
    public function __construct(
        private readonly string $serverPublicKey = self::SERVER_PUBLIC_KEY,
    ) {
    }

    /**
     * Encrypts a JSON payload for one request.
     *
     * @param array<string, mixed> $payload
     */
    public function seal(array $payload): SealedRequest
    {
        $clientKey = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        if ($clientKey === false) {
            throw new \RuntimeException('Could not create the request key pair.');
        }

        $details = openssl_pkey_get_details($clientKey);
        if ($details === false || !isset($details['key'])) {
            throw new \RuntimeException('Could not read the request public key.');
        }

        $key = self::deriveKey(self::publicKeyFromSpki($this->serverPublicKey), $clientKey);
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return new SealedRequest(
            body: self::encrypt($json, $key),
            clientPublicKey: self::spkiFromPem($details['key']),
            key: $key,
        );
    }

    /**
     * Decrypts an encrypted answer field (`data` or `ret`) with the key of its request.
     *
     * @throws \RuntimeException when the value is not a valid envelope for that key
     */
    public function open(string $value, #[\SensitiveParameter] string $key): string
    {
        $raw = base64_decode(self::padBase64($value), true);
        if ($raw === false || strlen($raw) <= self::IV_LENGTH + self::TAG_LENGTH) {
            throw new \RuntimeException('The answer is not an encrypted envelope.');
        }

        $iv = substr($raw, 0, self::IV_LENGTH);
        $tag = substr($raw, -self::TAG_LENGTH);
        $ciphertext = substr($raw, self::IV_LENGTH, -self::TAG_LENGTH);

        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plaintext === false) {
            throw new \RuntimeException('The answer could not be decrypted.');
        }

        return $plaintext;
    }

    /**
     * AES-256-GCM encryption in the envelope layout: base64(iv || ciphertext || tag).
     */
    public static function encrypt(string $plaintext, #[\SensitiveParameter] string $key): string
    {
        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LENGTH);
        if ($ciphertext === false) {
            throw new \RuntimeException('The request could not be encrypted.');
        }

        return base64_encode($iv . $ciphertext . $tag);
    }

    /**
     * SHA-256 of the ECDH shared secret (the x coordinate, as WebCrypto deriveBits returns it).
     */
    public static function deriveKey(\OpenSSLAsymmetricKey $peerPublicKey, \OpenSSLAsymmetricKey $privateKey): string
    {
        $shared = openssl_pkey_derive($peerPublicKey, $privateKey);
        if ($shared === false) {
            throw new \RuntimeException('Could not derive the request key.');
        }

        return hash('sha256', $shared, true);
    }

    public static function publicKeyFromSpki(string $spkiBase64): \OpenSSLAsymmetricKey
    {
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split($spkiBase64, 64, "\n") . "-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            throw new \RuntimeException('Invalid public key.');
        }

        return $key;
    }

    /**
     * Base64 SPKI DER out of a PEM public key.
     */
    public static function spkiFromPem(string $pem): string
    {
        return preg_replace('/-----(BEGIN|END) PUBLIC KEY-----|\s+/', '', $pem) ?? '';
    }

    private static function padBase64(string $value): string
    {
        $value = trim($value);
        $remainder = strlen($value) % 4;

        return $remainder === 0 ? $value : $value . str_repeat('=', 4 - $remainder);
    }
}
