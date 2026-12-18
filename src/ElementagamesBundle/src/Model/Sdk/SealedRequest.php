<?php

namespace App\ElementagamesBundle\Model\Sdk;

/**
 * One encrypted login API request: the body, the client public key header and the key that also opens the answer.
 */
final readonly class SealedRequest
{
    public function __construct(
        public string $body,
        public string $clientPublicKey,
        #[\SensitiveParameter]
        public string $key,
    ) {
    }
}
