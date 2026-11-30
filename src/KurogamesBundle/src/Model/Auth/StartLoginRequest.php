<?php

namespace App\KurogamesBundle\Model\Auth;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of the login and re-login requests. The password only travels to the Kuro SDK: it is never stored.
 */
final readonly class StartLoginRequest
{
    public function __construct(
        #[Assert\NotBlank(message: 'Email address is required.')]
        #[Assert\Email(message: 'Please enter a valid email address.')]
        #[Assert\Length(max: 255)]
        public string $email = '',
        #[Assert\NotBlank(message: 'Password is required.')]
        #[\SensitiveParameter]
        public string $password = '',
    ) {
    }
}
