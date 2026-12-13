<?php

namespace App\BooksBundle\Service\Editor\EpubCheck;

use App\BooksBundle\Model\Epub\EpubWorkingCopy;
use App\BooksBundle\Model\EpubCheck\EpubCheckReport;

/**
 * Turns EPUBCheck's report into the problems of the editor's ProblemList (README §6.8, §6.13):
 * {path, line, column, severity, message, source}, one per location.
 *
 * - severity: FATAL and ERROR are "error", WARNING "warning", INFO and USAGE "info";
 * - source: EPUBCheck's message ID ("RSC-005"), which its documentation explains;
 * - path: the entry of the working copy the location names. EPUBCheck's paths come from URLs, so a name with a space
 *   arrives as "%20": it is looked up as it is, then decoded, with the working copy's own lookup (NFC, letter case).
 *   The .epub itself (container-level messages) and any path the book does not have give null, "the whole book";
 *   a path that is not the .epub is then kept at the start of the message;
 * - the occurrences EPUBCheck only counted (beyond its 25 locations per message) become one more row of the book,
 *   and count in the totals;
 * - sorted by severity, then file (the whole book first), line and column.
 */
class EpubCheckProblemMapper
{
    private const array SEVERITIES = ['FATAL' => 'error', 'ERROR' => 'error', 'WARNING' => 'warning', 'INFO' => 'info', 'USAGE' => 'info'];
    private const array RANK = ['error' => 0, 'warning' => 1, 'info' => 2];

    /**
     * @param string $epubName the name of the checked .epub, as EPUBCheck was given it
     *
     * @return array{problems: list<array{path: ?string, line: ?int, column: ?int, severity: string, message: string, source: string}>, counts: array{error: int, warning: int, info: int}}
     */
    public function map(EpubCheckReport $report, EpubWorkingCopy $copy, string $epubName): array
    {
        $problems = [];
        $counts = ['error' => 0, 'warning' => 0, 'info' => 0];
        foreach ($report->messages as $message) {
            $severity = self::SEVERITIES[$message['severity']] ?? 'info';
            $locations = $message['locations'] !== [] ? $message['locations'] : [['path' => null, 'line' => null, 'column' => null, 'context' => null]];
            foreach ($locations as $location) {
                $path = $this->entryName($location['path'], $copy);
                $text = $message['message'];
                if ($path === null && $location['path'] !== null && !$this->isTheEpub($location['path'], $epubName)) {
                    $text = sprintf('%s: %s', $location['path'], $text);
                }
                $problems[] = [
                    'path' => $path,
                    'line' => $path === null ? null : $location['line'],
                    'column' => $path === null ? null : $location['column'],
                    'severity' => $severity,
                    'message' => $text,
                    'source' => $message['id'],
                ];
                ++$counts[$severity];
            }
            if ($message['additional_locations'] > 0) {
                $problems[] = [
                    'path' => null,
                    'line' => null,
                    'column' => null,
                    'severity' => $severity,
                    'message' => sprintf('%d more occurrence(s) not listed by EPUBCheck: %s', $message['additional_locations'], $message['message']),
                    'source' => $message['id'],
                ];
                $counts[$severity] += $message['additional_locations'];
            }
        }

        usort($problems, fn (array $a, array $b): int => [self::RANK[$a['severity']], $a['path'] !== null, $a['path'] ?? '', $a['line'] ?? 0, $a['column'] ?? 0]
            <=> [self::RANK[$b['severity']], $b['path'] !== null, $b['path'] ?? '', $b['line'] ?? 0, $b['column'] ?? 0]);

        return ['problems' => $problems, 'counts' => $counts];
    }

    private function entryName(?string $path, EpubWorkingCopy $copy): ?string
    {
        if ($path === null) {
            return null;
        }
        // A "#" of a file name would be "%23": an unencoded one starts a fragment
        $path = explode('#', $path, 2)[0];

        return $copy->resolve($path) ?? $copy->resolve(rawurldecode($path));
    }

    private function isTheEpub(string $path, string $epubName): bool
    {
        return $path === $epubName || str_ends_with($path, '/' . $epubName);
    }
}
