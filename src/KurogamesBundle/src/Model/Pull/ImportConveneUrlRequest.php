<?php

namespace App\KurogamesBundle\Model\Pull;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST .../pulls/import-url. The URL carries the record id, the only credential of the convene record API:
 * it is never logged nor echoed (its length is checked by the action: a violation would carry the value).
 */
final readonly class ImportConveneUrlRequest
{
    public function __construct(
        #[\SensitiveParameter]
        #[Assert\NotBlank(message: 'Paste the Convene History link.')]
        public string $url = '',
    ) {
    }
}
