<?php

namespace App\KurogamesBundle\Model\Sdk;

/**
 * Result of a login with the auto token ("auto.lg"). Only the new auto token is certain: Kuro has already
 * invalidated the one sent, so the answer is kept even when the rest is missing.
 */
final readonly class SdkAutoLoginResult
{
    /**
     * @param string      $autoToken Long-lived token for the next "auto.lg"; replaces the previous one, now invalid
     * @param string|null $code      One-time code to exchange for an access token (getToken), when returned
     * @param string|null $cuid      Kuro account id, when returned
     */
    public function __construct(
        #[\SensitiveParameter]
        public string $autoToken,
        #[\SensitiveParameter]
        public ?string $code = null,
        public ?string $cuid = null,
    ) {
    }
}
