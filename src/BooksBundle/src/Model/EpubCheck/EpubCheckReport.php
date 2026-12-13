<?php

namespace App\BooksBundle\Model\EpubCheck;

use App\BooksBundle\Exception\EpubCheckException;

/**
 * The JSON report of EPUBCheck (`--json <file>`, its CheckingReport), reduced to what the editor shows: the version
 * of EPUBCheck and its messages (README §6.13). The other parts of the report (checker counts, publication, items)
 * are not used.
 *
 * - EPUBCheck groups the occurrences of a message: one entry per message ID and text, with its locations. It lists at
 *   most 25 locations per entry by default; the others are only counted, in "additionalLocations".
 * - A location has the path of the file inside the EPUB, relative to its root. EPUBCheck makes it from a URL, so it
 *   may be percent-encoded ("Text/Chapter%201.xhtml"). Container-level messages have the path of the .epub itself.
 * - Lines and columns count from 1, -1 when unknown (kept here as null). Columns count characters of the line
 *   (Java's UTF-16 units, as CodeMirror's), after the byte order mark. An XML parser reports where it stood: often
 *   the end of the start tag, not its "<".
 * - Severities: FATAL (EPUBCheck could not go on), ERROR, WARNING, INFO, USAGE (only with --usage, not asked for).
 */
final readonly class EpubCheckReport
{
    /**
     * @param list<array{id: string, severity: string, message: string, suggestion: ?string, locations: list<array{path: ?string, line: ?int, column: ?int, context: ?string}>, additional_locations: int}> $messages
     */
    public function __construct(public ?string $version, public array $messages)
    {
    }

    /**
     * Reads the report EPUBCheck wrote.
     *
     * @throws EpubCheckException when it is not a report of EPUBCheck (empty, truncated, another format)
     */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new EpubCheckException('The report of EPUBCheck cannot be read: ' . $e->getMessage(), 0, $e);
        }
        if (!is_array($data) || !is_array($data['messages'] ?? null)) {
            throw new EpubCheckException('The report of EPUBCheck has no list of messages.');
        }

        $messages = [];
        foreach ($data['messages'] as $message) {
            if (!is_array($message)) {
                continue;
            }
            $locations = [];
            foreach (is_array($message['locations'] ?? null) ? $message['locations'] : [] as $location) {
                if (!is_array($location)) {
                    continue;
                }
                $line = self::position($location['line'] ?? null);
                $path = is_string($location['path'] ?? null) && $location['path'] !== '' ? $location['path'] : null;
                $locations[] = [
                    'path' => $path,
                    'line' => $line,
                    // A column without its line points nowhere
                    'column' => $line === null ? null : self::position($location['column'] ?? null),
                    'context' => is_string($location['context'] ?? null) ? $location['context'] : null,
                ];
            }
            $messages[] = [
                'id' => (string) ($message['ID'] ?? ''),
                'severity' => strtoupper((string) ($message['severity'] ?? 'ERROR')),
                'message' => (string) ($message['message'] ?? ''),
                'suggestion' => is_string($message['suggestion'] ?? null) ? $message['suggestion'] : null,
                'locations' => $locations,
                'additional_locations' => max(0, (int) ($message['additionalLocations'] ?? 0)),
            ];
        }
        $version = $data['checker']['checkerVersion'] ?? null;

        return new self(is_string($version) ? $version : null, $messages);
    }

    private static function position(mixed $value): ?int
    {
        return is_int($value) && $value > 0 ? $value : null;
    }
}
