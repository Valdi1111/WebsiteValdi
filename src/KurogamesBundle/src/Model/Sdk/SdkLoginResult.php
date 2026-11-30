<?php

namespace App\KurogamesBundle\Model\Sdk;

/**
 * Result of an email + password login ("emailPwd.lg"): every field is required. A login with the auto token
 * returns an SdkAutoLoginResult.
 */
final readonly class SdkLoginResult
{
    /**
     * @param string      $cuid      Kuro account id
     * @param string      $code      One-time code to exchange for an access token (getToken)
     * @param string      $autoToken Long-lived token for the next "auto.lg"
     * @param string|null $username  Account name, when returned
     * @param string|null $email     Account email, when returned
     */
    public function __construct(
        public string $cuid,
        #[\SensitiveParameter]
        public string $code,
        #[\SensitiveParameter]
        public string $autoToken,
        public ?string $username = null,
        public ?string $email = null,
    ) {
    }
}
