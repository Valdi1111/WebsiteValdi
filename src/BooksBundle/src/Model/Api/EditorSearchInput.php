<?php

namespace App\BooksBundle\Model\Api;

use App\BooksBundle\Model\EditorSearchScope;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * POST …/editor/search: a find and replace of the EPUB editor (README §6.11), and the search a Replace repeats
 * (EditorReplaceInput). The pattern sees the text as the editor shows it ("\n" line breaks, no byte order mark).
 */
final readonly class EditorSearchInput
{
    public function __construct(
        /** What to find: the text itself, or a PCRE regular expression with regex */
        #[Assert\NotBlank(message: 'Type what to find.')]
        #[Assert\Length(max: 10000)]
        public string            $find = '',

        /** What a match becomes: literal, or with $1, \1, ${1}, ${name}, \n and \t with regex */
        #[Assert\Length(max: 100000)]
        public string            $replace = '',

        public bool              $regex = false,

        public EditorSearchScope $scope = EditorSearchScope::Html,

        /** The file of the current tab, for the "current" scope */
        #[Assert\When(
            expression: 'this.scope.value === "current"',
            constraints: [new Assert\NotBlank(message: 'Open a text file to search in the current file.')],
        )]
        #[Assert\Length(max: 4096)]
        public ?string           $path = null,

        public bool              $caseSensitive = false,

        /** "." matches a line break too (regex only) */
        public bool              $dotAll = false,

        /** Sigil's "Minimal match": the quantifiers match as little as they can (regex only) */
        public bool              $minimal = false,

        /** A match must not start or end inside a word */
        public bool              $wholeWords = false,
    ) {
    }
}
