<?php

namespace App\KurogamesBundle\Exception;

/**
 * The SDK asks for a GeeTest v4 captcha before accepting the login: send the same login again with the solved
 * captcha.
 */
class KurogamesCaptchaRequiredException extends KurogamesException
{
    /**
     * UNVERIFIED: taken from open source clients, never observed here (Kuro asks for the captcha on a risk
     * basis). The only place where this code is written.
     */
    public const int CODE_CAPTCHA_REQUIRED = 41000;

    /** GeeTest v4 captcha id of the game */
    public const string CAPTCHA_ID = '1f4565ff7acc97b1a2fc97b921743aa4';

    public function __construct(string $message = 'Kuro Games asks for a captcha verification.')
    {
        parent::__construct($message, self::CODE_CAPTCHA_REQUIRED);
    }
}
