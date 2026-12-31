<?php

namespace App\MangaBundle\Model;

use App\MangaBundle\Entity\Part;

/**
 * What the name of a file or a folder says of a part: whether it is a volume or a chapter, and its number.
 *
 * - "v02", "vol. 2", "Volume 2" is a volume; "c012", "Ch.12", "Chapter 12.5", "Ep. 12", "Capitolo 12" a chapter.
 * - With both, it is the chapter of a volume ("Vol.01 Ch.005"), or a volume and the chapters it holds
 *   ("v01 (c001-007)").
 * - With neither, a plain number counts: the one at the start, else the last one. The name of the series and what is in
 *   brackets (years, groups) are left out first. The name does not say then what the part is ($kind is null).
 */
final readonly class PartName
{
    /** "12.5", but not the year of "v02.2020" */
    private const string DECIMALS = '(?:\.\d{1,2}(?!\d))?';
    private const string NUMBER = '(\d+' . self::DECIMALS . ')';
    /** Not inside a word, nor inside a number */
    private const string START = '(?<![\p{L}\p{N}])';
    /** The last volume of a file with several: "v01-03", "Vol. 1 - Vol. 3" */
    private const string UP_TO = '\s*[-–~+&]\s*(?:v\.?|vol(?:umes?|s)?[\s._#-]*)?(\d+)';
    private const string VOLUME = '/' . self::START . '(?:v\.?|vol(?:umes?|s)?[\s._#-]*)' . self::NUMBER . '(?:' . self::UP_TO . ')?/iu';
    private const string CHAPTER = '/' . self::START . '(?:c\.?|(?:ch(?:ap(?:ters?|s)?|s)?|cap(?:itolo)?|ep(?:isode|isodio|s)?)[\s._#-]*)' . self::NUMBER . '(\s*[-–~]\s*c?\d)?/iu';
    private const string BRACKETS = '/\([^()]*\)|\[[^\[\]]*]|\{[^{}]*}/u';
    /** Between dots: the "(2020)" of a name without spaces */
    private const string YEAR = '/\.(?:19|20)\d\d(?=\.|$)/';
    private const string SEASON = '/' . self::START . '(?:s|(?:season|stagione)[\s._-]*)(\d+)/iu';
    /** At most 4 digits: a longer number is a date or an id */
    private const string PLAIN = '(?<![\p{L}\d])(?<!\d\.)(\d{1,4}' . self::DECIMALS . ')(?![\d]|st\b|nd\b|rd\b|th\b)';

    /**
     * @param bool $several whether the file holds more volumes than the one of the number
     */
    private function __construct(public ?PartKind $kind, public ?float $number, public bool $several = false)
    {
    }

    /**
     * @param string $name   without the extension of a file
     * @param string $series the name of the folder of the series
     */
    public static function read(string $name, string $series = ''): self
    {
        $volume = preg_match(self::VOLUME, $name, $match) === 1 ? (float) $match[1] : null;
        $several = ($match[2] ?? 0) > $volume;
        if (preg_match(self::CHAPTER, $name, $match) === 1 && ($volume === null || !isset($match[2]))) {
            return new self(PartKind::Chapter, (float) $match[1]);
        }
        if ($volume !== null) {
            return new self(PartKind::Volume, $volume, $several);
        }

        if ($series !== '' && mb_stripos($name, $series) === 0) {
            $name = mb_substr($name, mb_strlen($series));
        }
        $name = (string) preg_replace([self::BRACKETS, self::YEAR, self::SEASON], ' ', $name);
        $several = preg_match('/' . self::PLAIN . self::UP_TO . '/iu', $name, $match) === 1 && $match[2] > $match[1];
        if (preg_match('/^[^\p{L}\p{N}]*' . self::PLAIN . '/iu', $name, $match) === 1) {
            return new self(null, (float) $match[1], $several);
        }
        $count = (int) preg_match_all('/' . self::PLAIN . '/iu', $name, $matches);

        return new self(null, $count > 0 ? (float) $matches[1][$count - 1] : null, $several);
    }

    /**
     * What the name of a part says, or the one of the folder it is in when it holds the pages ("Chapter 12/images").
     */
    public static function of(Part $part): self
    {
        $series = $part->getSeries()->getPath();
        $name = self::read($part->getName(), $series);

        return $part->getType() === PartType::Folder && $name->number === null && $part->getFolder() !== ''
            ? self::read(basename($part->getFolder()), $series)
            : $name;
    }

    /**
     * "S2 Ep. 1", "[Season 2] Ep. 1": the number of the season, null without one.
     */
    public static function season(string $name): ?int
    {
        return preg_match(self::SEASON, $name, $match) === 1 ? (int) $match[1] : null;
    }
}
