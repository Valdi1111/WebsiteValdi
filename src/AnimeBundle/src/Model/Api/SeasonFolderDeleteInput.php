<?php

namespace App\AnimeBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of the season folder delete route and of its preview.
 */
readonly class SeasonFolderDeleteInput
{
    public function __construct(
        /** "keep": files stay where they are; "temp": files go back to the temp folder with the provider names */
        #[Assert\Choice(choices: ['keep', 'temp'])]
        public string  $mode = 'keep',

        /** Fingerprint of the preview being applied (required to execute) */
        public ?string $fingerprint = null,
    ) {
    }
}
