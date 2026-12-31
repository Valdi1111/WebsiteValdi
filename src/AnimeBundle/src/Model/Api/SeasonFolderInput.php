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

        /** Folder relative to the root of its library, e.g. "/Show/Stagione 2" or "/Title (2022)" */
        #[Assert\NotBlank]
        #[Assert\Length(max: 255)]
        #[Assert\Regex(pattern: '#(^|/)\.\.?(/|$)#', match: false, message: 'The folder cannot contain "." or ".." segments.')]
        public string  $folder = '',

        /** Added to the provider episode numbers (always 0 in the films library) */
        #[SerializedName('episode_offset')]
        #[Assert\Range(min: -10000, max: 10000)]
        public int     $episodeOffset = 0,

        /** Fingerprint of the preview being applied (required to execute) */
        public ?string $fingerprint = null,

        /** Write the ".plexmatch" of the series folder */
        #[SerializedName('plexmatch_write')]
        public bool    $plexmatchWrite = true,

        /** Its title; null: the title of season 1 found on the tracker */
        #[SerializedName('plexmatch_title')]
        #[Assert\Length(max: 200)]
        #[Assert\Regex(pattern: '/[\r\n]/', match: false, message: 'The title must be on one line.')]
        public ?string $plexmatchTitle = null,

        /** Replace an existing ".plexmatch" with other content */
        #[SerializedName('plexmatch_replace')]
        public bool    $plexmatchReplace = false,

        /** The library of the folder: "series" (with the temp folder) or "films" (one "Title (Year)" folder per film) */
        #[Assert\Choice(choices: ['series', 'films'])]
        public string  $library = 'series',

        /** A film in parts: each file named "<name>_part<N>" (films library only, ignored in the series one) */
        public bool    $parts = false,

        /**
         * Edit only: names of the files without record that move with the season; null: the ones that are of the anime
         *
         * @var list<string>|null
         */
        #[SerializedName('unowned_files')]
        #[Assert\All([new Assert\Type('string'), new Assert\Length(max: 255)])]
        public ?array  $unownedFiles = null,
    ) {
    }
}
