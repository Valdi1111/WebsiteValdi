<?php

namespace App\AnimeBundle\Model\Api;

use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of the season folder create/edit routes and of their previews.
 */
readonly class SeasonFolderInput
{
    public function __construct(
        /** Tracker id of the anime (create only; the edit routes take it from the URL) */
        #[Assert\Positive]
        public ?int    $id = null,

        /** Folder relative to the library root, e.g. "/Show/Stagione 2" */
        #[Assert\NotBlank]
        #[Assert\Length(max: 255)]
        #[Assert\Regex(pattern: '#(^|/)\.\.?(/|$)#', match: false, message: 'The folder cannot contain "." or ".." segments.')]
        public string  $folder = '',

        /** Added to the provider episode numbers */
        #[SerializedName('episode_offset')]
        #[Assert\Range(min: -10000, max: 10000)]
        public int     $episodeOffset = 0,

        /** Fingerprint of the preview being applied (required to execute) */
        public ?string $fingerprint = null,
    ) {
    }
}
