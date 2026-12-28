<?php

namespace App\CoreBundle\Model\ReleaseNotes;

/**
 * The notes of one release, as the drawer "What's new" shows them.
 */
final readonly class ReleaseNotesView
{
    /**
     * @param string|null $title null for the old releases, whose notes have none
     * @param string      $url   the release on GitHub
     * @param string      $html  safe HTML, without the parts about the server
     */
    public function __construct(
        public string $version,
        public ?string $title,
        public \DateTimeImmutable $publishedAt,
        public string $url,
        public string $html,
    ) {
    }
}
