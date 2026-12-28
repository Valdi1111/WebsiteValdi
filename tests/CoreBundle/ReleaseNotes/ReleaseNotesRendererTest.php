<?php

namespace App\Tests\CoreBundle\ReleaseNotes;

use App\CoreBundle\Service\ReleaseNotes\ReleaseNotesRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReleaseNotesRendererTest extends TestCase
{
    private const string NOTES = <<<'MD'
        # v2.19.0: Release notes on the site

        - The menu of the avatar has a new entry, **"What's new"**.

        > [!IMPORTANT]
        > Publishing this release deploys it. The deploy runs one migration.
        > Secret of the box.

        ## Before publishing

        - `sudo apt install something`

        ---

        ## Games ([#300](https://github.com/Valdi1111/WebsiteValdi/pull/300))

        - A change of the games.

        > A quote of the notes.

        ## Internal

        ### Workers

        - One worker less.

        ## Before the summer

        - A change of the seasons.

        ## After the deploy

        1. Run a command.

        **Full Changelog**: https://github.com/Valdi1111/WebsiteValdi/compare/v2.18.0...v2.19.0
        MD;

    /**
     * @return iterable<string, array{string}>
     */
    public static function lineEndings(): iterable
    {
        yield 'Unix' => ["\n"];
        yield 'Windows, from the website of GitHub' => ["\r\n"];
    }

    #[DataProvider('lineEndings')]
    public function testShowsTheChangesWithoutThePartsAboutTheServer(string $lineEnding): void
    {
        $html = (new ReleaseNotesRenderer())->toHtml(str_replace("\n", $lineEnding, self::NOTES));

        $this->assertSame(<<<'HTML'
            <ul>
            <li>The menu of the avatar has a new entry, <strong>"What's new"</strong>.</li>
            </ul>
            <h2>Games (<a target="_blank" href="https://github.com/Valdi1111/WebsiteValdi/pull/300">#300</a>)</h2>
            <ul>
            <li>A change of the games.</li>
            </ul>
            <blockquote>
            <p>A quote of the notes.</p>
            </blockquote>
            <h2>Before the summer</h2>
            <ul>
            <li>A change of the seasons.</li>
            </ul>
            HTML, $html);
    }

    public function testHidesTheChangelogLinkAfterASectionThatIsShown(): void
    {
        $html = (new ReleaseNotesRenderer())->toHtml("## Games\n\nText.\n\n**Full Changelog**: https://github.com/a/b/compare/v1...v2\n");

        $this->assertSame("<h2>Games</h2>\n<p>Text.</p>", $html);
    }

    public function testEscapesHtmlAndUnsafeLinks(): void
    {
        $html = (new ReleaseNotesRenderer())->toHtml("<script>alert(1)</script>\n\n[link](javascript:alert(1))");

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('"javascript:', $html);
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function titles(): iterable
    {
        yield 'colon' => ["# v2.19.0: Release notes: on the site\n\nText.", 'Release notes: on the site'];
        yield 'dash of the releases up to v2.18.0' => ["# v2.18.0 — The manga site, rebuilt\n\nText.", 'The manga site, rebuilt'];
        yield 'version with four numbers' => ['# v1.4.3.2: Fix', 'Fix'];
        yield 'no title' => ["## New Features\n\n# v2.19.0: Not the first line", null];
        yield 'empty' => ['', null];
    }

    #[DataProvider('titles')]
    public function testReadsTheTitle(string $markdown, ?string $title): void
    {
        $this->assertSame($title, (new ReleaseNotesRenderer())->getTitle($markdown));
    }
}
