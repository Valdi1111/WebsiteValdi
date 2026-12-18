<?php

namespace App\ElementagamesBundle\Model\Gift;

use Symfony\Component\Validator\Constraints as Assert;

class RedeemCodeRequest
{
    #[Assert\NotBlank(message: 'Enter a code.')]
    #[Assert\Regex(pattern: '/^[A-Z0-9]{4,32}$/', message: 'A code has 4 to 32 letters and digits.')]
    private string $code = '';

    public function getCode(): string
    {
        return $this->code;
    }

    public function setCode(string $code): static
    {
        $this->code = self::normalize($code);

        return $this;
    }

    /**
     * Codes are shown in capitals and often pasted with spaces around them.
     */
    public static function normalize(string $code): string
    {
        return strtoupper(trim($code));
    }
}
