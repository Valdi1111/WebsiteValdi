<?php

namespace App\AnimeBundle\Service;

use App\AnimeBundle\Exception\InvalidEpisodeNumberException;
use App\AnimeBundle\Model\EpisodeFileName;
use App\AnimeBundle\Model\EpisodeNumbering;
use App\AnimeBundle\Model\EpisodeNumberingWarning;

/**
 * Computes the episode numbers and the file name of a provider episode for a season offset.
 *
 * Everything is derived from the provider originals (provider episode number and file name), never from
 * previously computed values: creating a download and renumbering an existing one give the same result.
 * See the "Episode numbering" section of the bundle README for the rules.
 */
readonly class EpisodeNumberCalculator
{
    /**
     * Last "marker + number" token of a file name, e.g. "_Ep_03", "_Episode-12", "_OVA_01", "_Ep_07-08", "_Ep_14.5".
     *
     * The greedy head makes the expression pick the LAST token, because a title may contain a marker word itself.
     * A marker must follow a separator (or start the name), so words like "Step_05" never match.
     */
    private const string FILE_TOKEN_REGEX = '/^(?<head>(?:.*[_.\- ])?)(?<marker>Episodio|Episode|Special|Movie|OVA|Ep)(?<separator>[_.\- ]?)(?<number>\d+(?:\.\d+)?(?:-\d+(?:\.\d+)?)?)(?<tail>(?![0-9]).*)$/is';

    /** A higher number is no episode, but a date or a typo (see parsePlausibleEpisodes()) */
    public const int MAX_EPISODE = 10000;

    /** One file with more episodes than this is not plausible: its second number is something else */
    private const int MAX_RANGE = 100;

    /** Separators of a file name: the ones the token expression accepts around a marker */
    private const string SEPARATORS = '_.- ';

    /**
     * Number the episode $originalEpisode (provider episode number) with the season $offset.
     *
     * - The provider episode number always wins: with a non-zero offset, the number after the last marker of the
     *   file name is replaced with provider episode number + offset, whatever it was (a mismatch is reported as a warning).
     * - With offset 0 the file name is kept byte for byte.
     * - Zero padding is kept: the integer part keeps at least the width it had in the file name.
     * - Ranges are written first-last ("19-21").
     * - A part of a film in parts ($part, see partFileName()): the episode numbers are the provider's, the file name
     *   loses its episode token and ends with "_part<N>"; the offset is not used (a film has none).
     *
     * @param int|null $part the position of the download among the parts of its film (1, 2...), null when it is not one
     * @throws InvalidEpisodeNumberException when the offset makes a number negative
     */
    public function compute(?string $originalEpisode, ?string $originalFile, int $offset, ?int $part = null): EpisodeNumbering
    {
        if ($part !== null) {
            $numbering = $this->compute($originalEpisode, $originalFile, 0);

            return new EpisodeNumbering($numbering->getNumbers(), $numbering->getEpisode(), $this->partFileName($originalFile, $part));
        }

        $pageNumbers = $this->parseEpisodes($originalEpisode);

        // Not a number nor a range (e.g. "OVA"): nothing can be offset, keep the provider values
        if ($pageNumbers === []) {
            return new EpisodeNumbering(
                numbers: [],
                episode: trim((string) $originalEpisode),
                file: $originalFile,
                warnings: $offset !== 0 ? [EpisodeNumberingWarning::unparsedEpisode] : [],
            );
        }

        $numbers = $this->applyOffset($pageNumbers, $offset);
        foreach ($numbers as $number) {
            if ($number < 0) {
                throw new InvalidEpisodeNumberException((string) $originalEpisode, $offset);
            }
        }

        $episode = $this->formatEpisodeString($numbers);

        if ($offset === 0 || $originalFile === null) {
            return new EpisodeNumbering($numbers, $episode, $originalFile);
        }

        if (!preg_match(self::FILE_TOKEN_REGEX, $originalFile, $matches)) {
            return new EpisodeNumbering($numbers, $episode, $originalFile, [EpisodeNumberingWarning::missingMarker]);
        }

        $warnings = [];
        // Loose comparison on purpose: [3] (page) equals [3] parsed from "03"
        if ($this->parseEpisodes($matches['number']) != $pageNumbers) {
            $warnings[] = EpisodeNumberingWarning::fileNumberMismatch;
        }

        $width = strlen(explode('.', explode('-', $matches['number'])[0])[0]);
        $token = $this->formatNumber($numbers[0], $width);
        if (count($numbers) > 1) {
            $token .= '-' . $this->formatNumber($numbers[array_key_last($numbers)], $width);
        }

        $file = $matches['head'] . $matches['marker'] . $matches['separator'] . $token . $matches['tail'];

        return new EpisodeNumbering($numbers, $episode, $file, $warnings);
    }

    /**
     * Number a file without record, which has no provider originals: $shift is added to the number of its own name. An
     * implausible range (see parsePlausibleEpisodes()) keeps its second number: "Show_Ep_05-1080p.mp4" +12 ->
     * "Show_Ep_17-1080p.mp4".
     *
     * @return EpisodeNumbering|null null when the name has no episode number
     * @throws InvalidEpisodeNumberException when the shift makes a number negative
     */
    public function shiftFileName(string $file, int $shift): ?EpisodeNumbering
    {
        $parsed = $this->parseFileName($file);
        $numbers = $this->parsePlausibleEpisodes($parsed?->number);
        if ($numbers === []) {
            return null;
        }
        $number = count($numbers) === 1 ? explode('-', $parsed->number)[0] : $parsed->number;
        $numbering = $this->compute($number, $parsed->head . $parsed->marker . $parsed->separator . $number, $shift);

        return new EpisodeNumbering($numbering->getNumbers(), $numbering->getEpisode(), $numbering->getFile() . substr($parsed->number, strlen($number)) . $parsed->tail);
    }

    /**
     * The name of part $part of a film in parts, as Plex joins them: the provider name without its last
     * "marker + number" token, separators left doubled by the cut reduced to one (and none at the ends of the name),
     * then "_part<N>" before the extension. "Name_Ep_01_SUB_ITA.mp4" part 1 -> "Name_SUB_ITA_part1.mp4"; a name
     * without marker only gets "_part<N>". Plex joins the parts only when their names differ by "part<N>" alone.
     */
    public function partFileName(?string $originalFile, int $part): ?string
    {
        if ($originalFile === null) {
            return null;
        }
        $parsed = $this->parseFileName($originalFile);
        $name = $parsed === null ? $originalFile : $parsed->head . $parsed->tail;
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $stem = $extension === '' ? $name : substr($name, 0, -strlen($extension) - 1);
        if ($parsed !== null) {
            // Only where the token was cut: "Name_" + "_SUB_ITA" -> "Name_SUB_ITA"
            $cut = strlen($parsed->head);
            $left = rtrim(substr($stem, 0, $cut), self::SEPARATORS);
            $right = ltrim(substr($stem, $cut), self::SEPARATORS);
            $separator = $parsed->head !== '' && strlen($left) < strlen(substr($stem, 0, $cut)) ? substr($stem, strlen($left), 1) : '_';
            $stem = $left === '' || $right === '' ? $left . $right : $left . $separator . $right;
        }
        $stem = rtrim($stem, self::SEPARATORS);

        return $stem . '_part' . $part . ($extension === '' ? '' : '.' . $extension);
    }

    /**
     * The part number of each download of a film in parts: its position among them ordered by provider episode
     * number, 1 for the first; equal episodes keep the order they are given in (give them by id). Null when an episode
     * is not a number (the parts cannot be ordered).
     *
     * @param array<int|string, ?string> $episodes provider episode number of each counted download, by key (its id)
     * @return array<int|string, int>|null
     */
    public function partNumbers(array $episodes): ?array
    {
        $order = [];
        foreach ($episodes as $key => $episode) {
            $numbers = $this->parseEpisodes($episode);
            if ($numbers === []) {
                return null;
            }
            $order[] = [$numbers[0], $key];
        }
        // Stable sort: equal episodes keep the given order
        usort($order, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $parts = [];
        foreach ($order as $position => [, $key]) {
            $parts[$key] = $position + 1;
        }

        return $parts;
    }

    /**
     * Split a file name around its last "marker + number" token, the one compute() replaces; null when it has none.
     *
     * The marker is matched case-insensitively, but the parts keep the bytes of the name: compare them byte for byte.
     */
    public function parseFileName(?string $file): ?EpisodeFileName
    {
        if ($file === null || !preg_match(self::FILE_TOKEN_REGEX, $file, $matches)) {
            return null;
        }

        return new EpisodeFileName($matches['head'], $matches['marker'], $matches['separator'], $matches['number'], $matches['tail']);
    }

    /**
     * Parse a provider episode number.
     *
     * - "7" -> [7], "07" -> [7], "7.5" -> [7.5]
     * - "7-9" (or "7_9") -> [7, 8, 9]: integer ranges are expanded
     * - "7.5-8" -> [7.5, 8]: other ranges keep their two ends
     * - anything else (descending range, text, empty) -> []
     *
     * @return list<int|float>
     */
    public function parseEpisodes(?string $rawEpisode): array
    {
        $raw = trim((string) $rawEpisode);

        if (preg_match('/^\d+(?:\.\d+)?$/', $raw)) {
            return [$this->normalizeNumber((float) $raw)];
        }

        if (!preg_match('/^(\d+(?:\.\d+)?)\s*[-_]\s*(\d+(?:\.\d+)?)$/', $raw, $matches)) {
            return [];
        }

        $start = (float) $matches[1];
        $end = (float) $matches[2];
        if ($end < $start) {
            return [];
        }

        if (floor($start) == $start && floor($end) == $end) {
            return range((int) $start, (int) $end);
        }

        return [$this->normalizeNumber($start), $this->normalizeNumber($end)];
    }

    /**
     * parseEpisodes() for a number that no provider page confirms, as the one of a file added by hand: a range is only
     * believed when it is plausible. Otherwise the second number is something else (a resolution, a date) and only the
     * first one counts: "05-1080" (from "Show_Ep_05-1080p.mp4") -> [5], "01-20241231" -> [1].
     *
     * Not for compute(): the numbering of a download follows its provider, whatever it says.
     *
     * @return list<int|float>
     */
    public function parsePlausibleEpisodes(?string $rawEpisode): array
    {
        // The two ends are read before anything is expanded: a date as an end would be millions of numbers
        $ends = preg_split('/\s*[-_]\s*/', trim((string) $rawEpisode));
        if (count($ends) === 2 && is_numeric($ends[0]) && is_numeric($ends[1])
            && ((float) $ends[1] > self::MAX_EPISODE || (float) $ends[1] - (float) $ends[0] >= self::MAX_RANGE)) {
            return $this->parseEpisodes($ends[0]);
        }

        return $this->parseEpisodes($rawEpisode);
    }

    /**
     * Format numbers as a display string: "19", "19.5", or "first-last" for several numbers.
     *
     * @param list<int|float> $numbers
     */
    public function formatEpisodeString(array $numbers): string
    {
        if ($numbers === []) {
            return '';
        }

        $string = $this->formatNumber($numbers[0], 0);
        if (count($numbers) > 1) {
            $string .= '-' . $this->formatNumber($numbers[array_key_last($numbers)], 0);
        }

        return $string;
    }

    /**
     * @param list<int|float> $numbers
     * @return list<int|float>
     */
    private function applyOffset(array $numbers, int $offset): array
    {
        return array_map(fn(int|float $number) => $this->normalizeNumber($number + $offset), $numbers);
    }

    /**
     * Whole numbers become integers, the others stay floats.
     */
    private function normalizeNumber(int|float $number): int|float
    {
        return floor($number) == $number ? (int) $number : (float) $number;
    }

    /**
     * Format a number, left-padding its integer part with zeros to $minIntegerWidth.
     */
    private function formatNumber(int|float $number, int $minIntegerWidth): string
    {
        [$integer, $fraction] = array_pad(explode('.', (string) $number, 2), 2, null);
        $integer = str_pad($integer, $minIntegerWidth, '0', STR_PAD_LEFT);

        return $fraction === null ? $integer : $integer . '.' . $fraction;
    }
}
