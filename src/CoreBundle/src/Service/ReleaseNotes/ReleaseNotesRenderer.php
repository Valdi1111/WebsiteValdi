<?php

namespace App\CoreBundle\Service\ReleaseNotes;

/**
 * Turns the Markdown of a GitHub release into what the users of the site read. docs/RELEASE_NOTES.md describes the
 * format, and has to change with this class.
 */
class ReleaseNotesRenderer
{
    /** Sections (##) for who runs the server: shown on GitHub only */
    private const array SERVER_SECTIONS = ['Before publishing', 'Internal', 'After the deploy'];

    private const string TITLE = '/\A# v[\d.]+\s*[:—-]\s*(.+)$/mu';

    /**
     * @return string|null the title without the version, null when the notes do not start with one
     */
    public function getTitle(string $markdown): ?string
    {
        return preg_match(self::TITLE, self::normalize($markdown), $matches) === 1 ? trim($matches[1]) : null;
    }

    public function toHtml(string $markdown): string
    {
        $markdown = preg_replace([
            self::TITLE,
            // The box about the deploy
            '/^> \[!IMPORTANT\]\n(?:>.*(?:\n|\z))*/m',
            '/^## (?:'.implode('|', self::SERVER_SECTIONS).')\s*$.*?(?=^## |\z)/ms',
            '/^\*\*Full Changelog\*\*:.*$/m',
            // The lines between the parts: some of these parts are gone
            '/^---$/m',
        ], '', self::normalize($markdown));

        $parsedown = new \Parsedown();
        // Escapes any HTML of the notes
        $parsedown->setSafeMode(true);

        return str_replace('<a href=', '<a target="_blank" href=', $parsedown->text(trim($markdown)));
    }

    /**
     * Notes edited on the website of GitHub come with Windows line endings.
     */
    private static function normalize(string $markdown): string
    {
        return trim(str_replace("\r\n", "\n", $markdown));
    }
}
