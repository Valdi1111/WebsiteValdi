<?php

namespace App\BooksBundle\Model;

/**
 * The files a find and replace of the EPUB editor goes through (README §6.11), like Sigil's "Look in". Only text
 * files are ever searched, in the order of the Book Browser (the Text files in spine order).
 */
enum EditorSearchScope: string
{
    /** The file of the tab shown in the editor (its path comes with the request) */
    case Current = 'current';
    /** The XHTML and HTML files (the Text group of the Book Browser) */
    case Html = 'html';
    /** The style sheets */
    case Css = 'css';
    /** The package document */
    case Opf = 'opf';
    /** The EPUB 2 table of contents */
    case Ncx = 'ncx';
    /** Every text file of the book (XHTML, CSS, OPF, NCX, SVG, XML...) */
    case All = 'all';
}
