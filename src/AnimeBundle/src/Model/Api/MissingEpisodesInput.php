<?php

namespace App\AnimeBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of the route that looks for the missing episodes of a season folder on the provider page.
 */
readonly class MissingEpisodesInput
{
    public function __construct(
        /**
         * An episode page of the anime, typed by the user when the page of its last download cannot be used: checked
         * like the URL of "Add download" (EpisodeDownloadRequest), then against the providers. Null: that page.
         */
        #[Assert\NotBlank(message: 'The URL of an episode page is required.', allowNull: true)]
        #[Assert\Url]
        public ?string $url = null,
    ) {
    }
}
