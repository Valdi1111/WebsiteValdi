<?php

namespace App\BooksBundle\Model\Epub;

use App\BooksBundle\Exception\EditorException;

/**
 * The markup of an XML file read in its bytes, in one pass, for the changes made to a page as text (the split and
 * merge of README §6.18, BookSplitMerge): each start tag, end tag, empty-element tag, comment, CDATA section,
 * processing instruction, DOCTYPE and entity or character reference, with its byte offset and length. The text between
 * them is not given: it is what lies between two tokens.
 *
 * It reads a well-formed file right, and only such a file is given to it (XmlWellFormednessChecker first): what it
 * cannot read stops it with an EditorException rather than a guess. The patterns are anchored at each "<" or "&" and
 * possessive, and comments, CDATA sections and processing instructions are found with strpos(), so that neither a
 * long comment nor a tag with thousands of attributes meets PCRE's limits.
 */
final class XhtmlTokenizer
{
    public const int START = 1;
    public const int END = 2;
    public const int EMPTY = 3;
    public const int COMMENT = 4;
    public const int CDATA = 5;
    public const int PROCESSING_INSTRUCTION = 6;
    public const int DOCTYPE = 7;
    public const int REFERENCE = 8;

    private const string START_TAG = '/\G<([^\s\/>!?]++)((?:\s++[^\s=\/>]++\s*+=\s*+(?:"[^"]*+"|\'[^\']*+\'))*+)\s*+(\/?)>/';
    private const string END_TAG = '/\G<\/([^\s\/>]++)\s*+>/';
    private const string DOCTYPE_DECLARATION = '/\G<!DOCTYPE(?:[^\[>]++|\[[^\]]*+\])*+>/';
    private const string ENTITY_REFERENCE = '/\G&(?:#[0-9]++|#x[0-9A-Fa-f]++|[^\s&;<>"\'#]++);/';
    private const string ATTRIBUTE = '/\s++([^\s=\/>]++)\s*+=\s*+(?:"([^"]*+)"|\'([^\']*+)\')/';

    /**
     * The tokens of the bytes, in their order: [type, offset, length, name]. The name is the element's qualified name
     * ("p", "svg:svg") for the tags, null for the others.
     *
     * @return \Generator<int, array{int, int, int, ?string}>
     *
     * @throws EditorException when the bytes hold markup that cannot be read (they are not well-formed)
     */
    public static function tokens(string $bytes): \Generator
    {
        $length = strlen($bytes);
        $position = 0;
        while (true) {
            $position += strcspn($bytes, '<&', $position);
            if ($position >= $length) {
                return;
            }
            if ($bytes[$position] === '&') {
                if (!preg_match(self::ENTITY_REFERENCE, $bytes, $match, 0, $position)) {
                    throw self::unreadable($bytes, $position);
                }
                yield [self::REFERENCE, $position, strlen($match[0]), null];
                $position += strlen($match[0]);
                continue;
            }
            $opening = substr($bytes, $position, 9);
            [$type, $end] = match (true) {
                str_starts_with($opening, '<!--') => [self::COMMENT, self::after($bytes, '-->', $position + 4)],
                $opening === '<![CDATA[' => [self::CDATA, self::after($bytes, ']]>', $position + 9)],
                str_starts_with($opening, '<?') => [self::PROCESSING_INSTRUCTION, self::after($bytes, '?>', $position + 2)],
                default => [null, null],
            };
            if ($type !== null) {
                if ($end === null) {
                    throw self::unreadable($bytes, $position);
                }
                yield [$type, $position, $end - $position, null];
                $position = $end;
                continue;
            }
            if (str_starts_with($opening, '<!')) {
                if (!preg_match(self::DOCTYPE_DECLARATION, $bytes, $match, 0, $position)) {
                    throw self::unreadable($bytes, $position);
                }
                yield [self::DOCTYPE, $position, strlen($match[0]), null];
            } elseif (str_starts_with($opening, '</')) {
                if (!preg_match(self::END_TAG, $bytes, $match, 0, $position)) {
                    throw self::unreadable($bytes, $position);
                }
                yield [self::END, $position, strlen($match[0]), $match[1]];
            } else {
                if (!preg_match(self::START_TAG, $bytes, $match, 0, $position)) {
                    throw self::unreadable($bytes, $position);
                }
                yield [$match[3] === '/' ? self::EMPTY : self::START, $position, strlen($match[0]), $match[1]];
            }
            $position += strlen($match[0]);
        }
    }

    /**
     * The attributes of a start tag (its bytes, from "<" to ">"): each one with its name, its value (character and
     * entity references decoded, XHTML's named entities too) and the byte range of the whole attribute in the tag,
     * the white space before it included, so that removing that range removes the attribute.
     *
     * @return list<array{name: string, value: string, offset: int, length: int}>
     */
    public static function attributes(string $tag): array
    {
        preg_match_all(self::ATTRIBUTE, $tag, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        $attributes = [];
        foreach ($matches as $match) {
            $raw = $match[2][0] ?? $match[3][0] ?? '';
            $attributes[] = [
                'name' => (string) $match[1][0],
                'value' => html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'offset' => $match[0][1],
                'length' => strlen((string) $match[0][0]),
            ];
        }

        return $attributes;
    }

    /**
     * The value of an attribute of a start tag, null when it has none.
     */
    public static function attribute(string $tag, string $name): ?string
    {
        foreach (self::attributes($tag) as $attribute) {
            if ($attribute['name'] === $name) {
                return $attribute['value'];
            }
        }

        return null;
    }

    /**
     * A start tag without some of its attributes, every other byte as it was.
     *
     * @param list<string> $names
     */
    public static function withoutAttributes(string $tag, array $names): string
    {
        foreach (array_reverse(self::attributes($tag)) as $attribute) {
            if (in_array($attribute['name'], $names, true)) {
                $tag = substr_replace($tag, '', $attribute['offset'], $attribute['length']);
            }
        }

        return $tag;
    }

    /**
     * The local name of an element, lower-cased ("svg" for "svg:svg").
     */
    public static function localName(string $name): string
    {
        $colon = strrpos($name, ':');

        return strtolower($colon === false ? $name : substr($name, $colon + 1));
    }

    /**
     * Where the first $needle at or after $from ends, null when there is none.
     */
    private static function after(string $bytes, string $needle, int $from): ?int
    {
        $found = strpos($bytes, $needle, $from);

        return $found === false ? null : $found + strlen($needle);
    }

    private static function unreadable(string $bytes, int $offset): EditorException
    {
        return new EditorException(sprintf('The markup at line %d cannot be read.', substr_count($bytes, "\n", 0, $offset) + 1));
    }
}
