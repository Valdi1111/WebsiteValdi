<?php

namespace App\KurogamesBundle\Model\Sdk;

/**
 * Access token returned by "getToken.lg" (valid 72 hours at the time of writing).
 */
final readonly class SdkToken
{
    /**
     * @param int $expiresIn Lifetime in seconds
     */
    public function __construct(
        #[\SensitiveParameter]
        public string $accessToken,
        public int $expiresIn,
    ) {
    }
}
