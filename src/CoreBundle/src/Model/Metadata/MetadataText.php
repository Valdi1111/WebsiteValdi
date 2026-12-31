<?php

namespace App\CoreBundle\Model\Metadata;

/**
 * The descriptions of MangaBaka are in Markdown, some with HTML tags: the pages show plain text.
 */
final class MetadataText
{
    private const array REPLACEMENTS = [
        '~<br\s*/?>~i' => "\n",
        '~</?[a-z][^<>]*>~i' => '',
        // A link: its text stays
        '/!?\[([^\[\]]*)]\([^()\s]*\)/' => '$1',
        // A line between two descriptions
        '/^[ \t]*([-*_])(?:[ \t]*\1){2,}[ \t]*$/m' => '',
        '/(\*\*|__)(?=\S)(.+?)(?<=\S)\1/s' => '$2',
        '/(?<![\w*\\\\])([*_])(?=\S)(.+?)(?<=[^\s\\\\])\1(?![\w*])/s' => '$2',
        '/\\\\([\\\\`*_{}\[\]()#+\-.!>~|])/' => '$1',
        '/[ \t]+$/m' => '',
        '/\n{3,}/' => "\n\n",
    ];

    /**
     * @return string|null null when nothing is left
     */
    public static function plain(?string $text): ?string
    {
        // The soft hyphens come from the text of the publishers
        $text = str_replace(["\r\n", "\u{00AD}"], ["\n", ''], $text ?? '');
        $text = (string) preg_replace(array_keys(self::REPLACEMENTS), array_values(self::REPLACEMENTS), $text);
        $text = trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return $text === '' ? null : $text;
    }
}
