<?php

namespace App\AnimeBundle\Command;

use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Model\Library\LibraryCandidate;
use App\AnimeBundle\Model\Library\LibraryCheckEntry;
use App\AnimeBundle\Model\Library\LibraryCheckSeries;
use App\AnimeBundle\Model\Library\LibraryCheckStatus;
use App\AnimeBundle\Model\Library\LibraryIssueClass;
use App\AnimeBundle\Service\Library\AnimeLibraryChecker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'anime:library:check', description: 'Compare the download records with the files on disk (read-only)')]
class AnimeLibraryCheckCommand extends Command
{
    /** Exit code when the library cannot be checked (disk not mounted, season folder operation pending) */
    public const int NOT_CHECKED = 2;

    public function __construct(
        private readonly AnimeLibraryChecker $checker,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('tracker', null, InputOption::VALUE_REQUIRED, 'Only the series of this tracker (myanimelist, anilist)')
            ->addOption('anime', null, InputOption::VALUE_REQUIRED, 'Only this anime (its tracker id; needs --tracker)')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print the whole report as JSON (the same as GET /api/library-check)')
            ->setHelp(<<<'HELP'
                Walks the whole anime library once and compares it with the download records, series by series.
                It never changes anything: no file, no record. Fixing what it finds is up to you.

                For each series it reports:
                  <info>moved</info>                 the file is missing, and files that can be it were found elsewhere
                                        (same name scheme, exactly the name the provider originals give with
                                        some offset); a proposal "folder X, offset K" when one pair explains
                                        at least 2 of them and beats every other pair
                  <info>file_missing</info>          completed, file missing, nothing found, the folder exists
                  <info>folder_missing</info>        completed, file missing, nothing found, the folder does not exist
                  <info>partial</info>               completed, only pieces of a download on disk (Retry resumes it)
                  <info>association_differs</info>   the files are present, but another season folder/offset fits them
                  <info>records_stale</info>         folders and names fit the season folder, only episode numbers are old
                  <info>misaligned</info>            the files are present, no season folder/offset fits them all
                  <info>duplicate</info>             two records on the same file
                  <info>blocking_file</info>         a file with no record sits where the reorganization would put a
                                        download: the season folder drawer would refuse
                and two notes: episode_numbers (another offset would give the right episode numbers without moving
                files) and unowned_files (video files with no record in the season folder).

                Exit codes: 0 everything is aligned (only notes and downloads marked as removed), 1 problems found, 2 not checked (the library is
                unreachable or a season folder operation waits for its recovery).

                  <info>php %command.full_name%</info>
                  <info>php %command.full_name% --tracker=myanimelist --anime=54492</info>
                  <info>php %command.full_name% --json > report.json</info>
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $tracker = $input->getOption('tracker');
        $anime = $input->getOption('anime');
        if ($anime !== null && ($tracker === null || !ctype_digit((string) $anime))) {
            $io->error('--anime needs --tracker and a numeric id.');
            return Command::INVALID;
        }

        $report = $this->checker->check($tracker !== null ? (string) $tracker : null, $anime !== null ? (int) $anime : null);

        if ($input->getOption('json')) {
            $output->writeln(json_encode($report->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            return $this->exitCode($report->status, $report->hasIssues());
        }

        if ($report->status !== LibraryCheckStatus::ok) {
            $io->error((string) $report->message);
            return self::NOT_CHECKED;
        }

        if ($tracker !== null && $report->downloads === 0) {
            $io->warning(sprintf('No download matches --tracker=%s%s: check the tracker name (myanimelist, anilist) and the id.', $tracker, $anime !== null ? ' --anime=' . $anime : ''));
            return Command::SUCCESS;
        }

        $io->text(sprintf('Read %d folders and %d files in %d ms; %d downloads in %d series examined; %d video files have no record.',
            $report->folders, $report->files, $report->durationMs, $report->downloads, $report->seriesTotal, $report->unownedVideos));

        foreach ($report->series as $series) {
            $this->printSeries($io, $series);
        }

        $counts = array_filter($report->counts());
        if ($counts !== []) {
            $io->table(['Class', 'Downloads'], array_map(null, array_keys($counts), array_values($counts)));
        }
        if (!$report->hasIssues()) {
            $io->success(match (true) {
                $counts !== [] => 'Everything is aligned (only notes and downloads marked as removed).',
                $report->series !== [] => 'Everything is aligned (notes only).',
                default => 'Everything is aligned.',
            });
            return Command::SUCCESS;
        }
        $io->warning(sprintf('%d series with problems. Nothing was changed.', count(array_filter($report->series, static fn(LibraryCheckSeries $series): bool => array_filter($series->classes(), static fn(LibraryIssueClass $class): bool => $class->isProblem()) !== []))));

        return Command::FAILURE;
    }

    private function printSeries(SymfonyStyle $io, LibraryCheckSeries $series): void
    {
        $io->section(sprintf('%s [%s]', $series->title, $series->key));
        $io->text($series->seasonFolder !== null
            ? sprintf('Season folder: %s, offset %d', Library::from($series->seasonFolder['library'])->display($series->seasonFolder['folder']), $series->seasonFolder['offset'])
            : 'No season folder');

        $proposal = $series->relink['proposal'] ?? null;
        if ($proposal !== null) {
            $io->text(sprintf('<info>Found:</info> %d of %d missing files are in %s with offset %d.', $proposal['explained'], $proposal['missing'], Library::from($proposal['library'])->display($proposal['folder']), $proposal['offset']));
        }
        foreach ($series->relink['alternatives'] ?? [] as $alternative) {
            $io->text(sprintf('<comment>Equally likely:</comment> %s with offset %d (%d files).', Library::from($alternative['library'])->display($alternative['folder']), $alternative['offset'], $alternative['explained']));
        }
        if ($series->association !== null) {
            $io->text(sprintf('<info>Season folder that fits:</info> %s, offset %d (%s; %d files would move).',
                Library::from($series->association['library'])->display($series->association['folder']), $series->association['offset'], $series->association['kind'], $series->association['files_to_move']));
        }
        foreach ($series->notes as $note) {
            $io->text('<comment>Note:</comment> ' . ($note['type'] === 'unowned_files'
                    ? sprintf('%d video files with no record in %s: %s', $note['count'], Library::from($note['library'])->display($note['folder']), implode(', ', $note['names']))
                    : $note['message']));
        }

        $rows = array_map(static fn(LibraryCheckEntry $entry): array => [
            $entry->record->id,
            $entry->record->state->value,
            $entry->record->library->display($entry->record->folder, $entry->record->file) . ' (' . $entry->fileStatus->value . ')',
            implode("\n", array_map(static fn(array $issue): string => $issue['class'], $entry->toArray()['issues'])),
            implode("\n", array_map(static fn(LibraryCandidate $candidate): string => sprintf('%s (offset %d)%s', $candidate->library->display($candidate->folder, $candidate->file), $candidate->offset, $candidate->proposed ? ' *' : ''), $entry->getCandidates())),
        ], $series->entriesWithIssues());
        if ($rows !== []) {
            $io->table(['Download', 'State', 'File', 'Issues', 'Candidates (* = proposed)'], $rows);
        }
    }

    private function exitCode(LibraryCheckStatus $status, bool $hasIssues): int
    {
        return match (true) {
            $status !== LibraryCheckStatus::ok => self::NOT_CHECKED,
            $hasIssues => Command::FAILURE,
            default => Command::SUCCESS,
        };
    }
}
