<?php

namespace App\Tests\AnimeBundle\Model;

use App\AnimeBundle\Model\EpisodeDownloadOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which rows of the "Add download" preview can be chosen, and which start chosen, for every outcome.
 */
class EpisodeDownloadOutcomeTest extends TestCase
{
    /**
     * @return iterable<string, array{0: EpisodeDownloadOutcome, 1: bool, 2: bool}>
     */
    public static function outcomes(): iterable
    {
        yield 'new download' => [EpisodeDownloadOutcome::created, true, true];
        yield 'queued again' => [EpisodeDownloadOutcome::retried, true, true];
        yield 'waiting for its link' => [EpisodeDownloadOutcome::waiting_link, true, true];
        // Replaces a complete file: left to the user
        yield 'redownload' => [EpisodeDownloadOutcome::redownload, true, false];
        // Saving records the refusal, which "Switch provider and download" starts from
        yield 'refused, other provider' => [EpisodeDownloadOutcome::rejected_provider, true, false];
        yield 'refused, file name taken' => [EpisodeDownloadOutcome::rejected_collision, true, false];
        // Nothing would happen
        yield 'already queued' => [EpisodeDownloadOutcome::already_queued, false, false];
        yield 'already downloaded' => [EpisodeDownloadOutcome::already_downloaded, false, false];
        yield 'downloading now' => [EpisodeDownloadOutcome::in_progress, false, false];
        yield 'cancelled' => [EpisodeDownloadOutcome::cancelled, false, false];
    }

    #[DataProvider('outcomes')]
    public function testSelection(EpisodeDownloadOutcome $outcome, bool $selectable, bool $selected): void
    {
        self::assertSame($selectable, $outcome->isSelectable());
        self::assertSame($selected, $outcome->isSelectedByDefault());
    }

    public function testOnlyQueuedEpisodesGetAFile(): void
    {
        $writing = array_filter(EpisodeDownloadOutcome::cases(), static fn(EpisodeDownloadOutcome $o): bool => $o->writesFile());

        self::assertSame([EpisodeDownloadOutcome::created, EpisodeDownloadOutcome::waiting_link, EpisodeDownloadOutcome::retried, EpisodeDownloadOutcome::redownload], array_values($writing));
    }

    public function testEveryOutcomeIsCovered(): void
    {
        self::assertCount(count(EpisodeDownloadOutcome::cases()), iterator_to_array(self::outcomes()));
    }
}
