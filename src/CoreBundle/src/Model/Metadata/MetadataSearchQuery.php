<?php

namespace App\CoreBundle\Model\Metadata;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Query string of a search of a series, such as GET /api/metadata/search.
 */
readonly class MetadataSearchQuery
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255)]
        public string $q = '',
    ) {
    }
}
