<?php

namespace App\BooksBundle\Service\Editor;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Model\Epub\EpubCss;
use App\BooksBundle\Model\Epub\EpubEncryption;
use App\BooksBundle\Model\Epub\EpubLinks;
use App\BooksBundle\Model\Epub\EpubPackage;
use App\BooksBundle\Model\Epub\EpubPageMarkup;
use App\BooksBundle\Model\Epub\EpubText;
use App\BooksBundle\Model\Epub\EpubTextPositions;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;
use App\BooksBundle\Service\Epub\EpubPackageReader;

/**
 * The reports of a book open in the editor (BooksBundle README §6.16), like Sigil's, read from the working copy
 * without changing it (BookEditor::inspect()):
 * - broken links: the references whose file the book does not have (EpubReferences::scan() resolves each one), and
 *   the "#fragments" that no element of their page has, links of a page to itself included;
 * - unused files: the files that nothing uses, from the spine, the cover, the nav, the NCX, the guide and the
 *   package's other uses, then every file a used file refers to;
 * - CSS classes: the classes the selectors of the style sheets and <style> elements mention that no page uses, and
 *   the classes pages use that no selector mentions.
 *
 * And the cleanup of the unused CSS rules (EpubCss::withoutUnusedRules()), in the style sheets only (the <style>
 * elements of the pages are reported, never changed): cssCleanupPreview() writes nothing, cssCleanup() cleans each
 * file again on the server and writes it through BookEditor::change(), only while it is still as it was previewed.
 *
 * What could not be read is said, and makes nothing look unused: a file a used file refers to may hide in a file that
 * was not read (not UTF-8, too large, PCRE's limits) or not well-formed (README §6.10: the patterns are only sure in a
 * well-formed file), and so may a class.
 */
class BookReports
{
    /** Most rows of each list of a report (its total counts them all) */
    public const int MAX_ROWS = 1000;

    private const string NCX_MEDIA_TYPE = 'application/x-dtbncx+xml';

    public function __construct(
        private readonly BookEditor               $editor,
        private readonly EpubReferences           $references,
        private readonly XmlWellFormednessChecker $checker,
    ) {
    }

    /**
     * The reports of the whole book:
     * - links: {broken: {rows: [{path, line, column, href, target, reason, message}], total, capped}, not_checked: the
     *   same for the fragments whose page could not be read}; reason "missing_file", "missing_fragment" or
     *   "not_checked"; target the file the link resolves to (the path it names when the book has none);
     * - files: {available, reason, certain, unused: [{path, media_type, size, referenced_by}], maybe_used: [{path,
     *   media_type, size, referenced_by, mentioned_by}], unread: [{path, reason}]}: available is false without a package
     *   document that parses; certain is false when a used file could not be read or is not well-formed, or when the
     *   book has other renditions (unread), and then no file is sure to be unused; referenced_by: the files, unused
     *   themselves, that refer to it; maybe_used: the files nothing refers to whose name a used text file holds all the
     *   same (mentioned_by), where no pattern sees it (image-set(), longdesc, a script...): never offered for deletion;
     * - classes: {unused: {rows: [{class, path, line, column}], total, capped}, undefined: {rows: [{class, path, line,
     *   column, count}], total, capped}, defined, used, certain, unread: [{path, reason}], style_problems: [{path, line,
     *   column, message}]}: unused, one row per class and file that mentions it in a selector; undefined, one row per
     *   class and page that uses it (count: how many times); certain is false when a page could not be read or is not
     *   well-formed (unread); removable_rules: how many rules the cleanup would remove from the style sheets (0 while
     *   not certain);
     * - scripts: the script files of the book, which may load files or set classes by name;
     * - skipped: [{path, reason}] the files that could not be read; not_well_formed: the XML files that are not;
     * - checked: {files, pages, style_sheets}.
     * - inline_scripts: the pages with a <script> that has code in it.
     *
     * Lines and columns count from 1, the column in UTF-16 units of the line, as the editor shows it (openAt).
     *
     * @throws EditorNotFoundException when the book is not open in the editor
     */
    public function reports(Book $book): array
    {
        return $this->editor->inspect($book, function (EpubWorkingCopy $copy, ?EpubPackage $package): array {
            $book = $this->read($copy, $package);

            return [
                'links' => $this->links($book),
                'files' => $this->unusedFiles($copy, $package, $book),
                'classes' => $this->classes($book),
                'scripts' => $this->scripts($copy, $package),
                'inline_scripts' => $book['inline_scripts'],
                'skipped' => $book['skipped'],
                'not_well_formed' => array_keys($book['not_well_formed']),
                'checked' => ['files' => count($book['files']), 'pages' => count($book['markup']), 'style_sheets' => count($book['sheets'])],
            ];
        });
    }

    /**
     * What the cleanup of the unused CSS rules would remove, nothing written: for each style sheet that has unused
     * rules, its text and the text without them, as the editor shows them ("\n" line breaks, no byte order mark), and
     * the rules removed (each with its selectors, or the prelude of a block left empty, at its line). The style
     * sheets that cannot be cleaned (not read, not UTF-8, CSS reads them with errors) come back in skipped, and the
     * scripts of the book (script files, pages with inline scripts), which may set classes, in scripts.
     *
     * @return array{files: list<array{path: string, etag: string, cleaned_etag: string, original: string, cleaned: string, removed: list<array{selector: string, line: int}>}>, skipped: list<array{path: string, reason: string}>, scripts: list<string>}
     *   etag: the sha1 of the file the preview was made from, cleaned_etag: the sha1 of the bytes it would write; both
     *   to give back to cssCleanup()
     *
     * @throws EditorException          while a page cannot be read or is not well-formed: no class is sure to be unused
     * @throws EditorNotFoundException when the book is not open in the editor
     */
    public function cssCleanupPreview(Book $book): array
    {
        return $this->editor->inspect($book, function (EpubWorkingCopy $copy, ?EpubPackage $package): array {
            $book = $this->read($copy, $package);
            $files = [];
            $skipped = [];
            foreach ($this->cleanups($book, $this->surelyUsedClasses($book)) as $name => $cleanup) {
                if (isset($cleanup['reason'])) {
                    $skipped[] = ['path' => $name, 'reason' => $cleanup['reason']];
                    continue;
                }
                $positions = new EpubTextPositions($book['bytes'][$name]);
                $files[] = [
                    'path' => $name,
                    'etag' => sha1($book['bytes'][$name]),
                    'cleaned_etag' => sha1($cleanup['bytes']),
                    'original' => (string) EpubText::decode($book['bytes'][$name])?->text,
                    'cleaned' => (string) EpubText::decode($cleanup['bytes'])?->text,
                    'removed' => array_map(static fn (array $rule): array => ['selector' => $rule['selector'], 'line' => $positions->line($rule['offset'])], $cleanup['removed']),
                ];
            }

            return ['files' => $files, 'skipped' => $skipped, 'scripts' => [...$this->scripts($copy, $package), ...$book['inline_scripts']]];
        });
    }

    /**
     * The cleanup of the unused CSS rules, written: each style sheet is cleaned again on the server, from the pages as
     * they are now, and written only if it is still the one the preview was made from (its sha1) and the cleanup
     * still removes what the preview showed (the sha1 of the bytes it writes: a page changed since may use a class
     * again); its byte order mark and line breaks stay, since only the bytes of the rules removed go. The others come
     * back in skipped.
     *
     * @param list<array{path: string, etag: string, cleaned_etag: string}> $files
     *
     * @return array{result: array{cleaned: list<array{path: string, removed: int}>, skipped: list<array{path: string, reason: string}>}, changed: list<array{path: string, etag: string}>, state: array}
     *   removed: how many rules went from the file (the blocks left empty not counted)
     *
     * @throws EditorException          while a page cannot be read or is not well-formed: nothing is written
     * @throws EditorNotFoundException when the book is not open in the editor
     */
    public function cssCleanup(Book $book, array $files): array
    {
        return $this->editor->change($book, 'css_cleanup', function (EpubWorkingCopy $copy, ?EpubPackage $package) use ($files): array {
            $book = $this->read($copy, $package);
            $cleanups = $this->cleanups($book, $this->surelyUsedClasses($book), all: true);
            $cleaned = [];
            $skipped = [];
            foreach ($files as ['path' => $path, 'etag' => $etag, 'cleaned_etag' => $cleanedEtag]) {
                $name = $copy->resolve($path);
                $cleanup = $name !== null ? ($cleanups[$name] ?? null) : null;
                $reason = match (true) {
                    $name === null => 'The book has no such file.',
                    $cleanup === null => 'Not a style sheet.',
                    isset($cleanup['reason']) => $cleanup['reason'],
                    sha1($book['bytes'][$name]) !== $etag => 'The file changed since the cleanup was previewed: preview it again.',
                    $cleanup['removed'] === [] => 'No unused rule is left in it.',
                    sha1($cleanup['bytes']) !== $cleanedEtag => 'What the cleanup removes changed since it was previewed (the pages changed): preview it again.',
                    default => null,
                };
                if ($reason !== null) {
                    $skipped[] = ['path' => $name ?? $path, 'reason' => $reason];
                    continue;
                }
                $copy->write($name, $cleanup['bytes']);
                $cleaned[] = ['path' => $name, 'removed' => self::countRules($cleanup['removed'])];
            }

            return ['cleaned' => $cleaned, 'skipped' => $skipped];
        });
    }

    /**
     * Everything the reports read from the working copy, once:
     * - files: EpubReferences::scan()'s, the files that may refer to others with their bytes and references;
     * - unread: name => reason, the files whose references are not known (scan()'s skipped and unreadable);
     * - pages: name => true, the XHTML and SVG files and the items of the spine but images, fonts, audio and video (read
     *   or not); a page the scan does not read is unread;
     * - markup: name => EpubPageMarkup of each page read; its reason in unread when it could not be; inline_scripts:
     *   the pages with a <script> that has code in it;
     * - an XML file that declares entities of its own (<!ENTITY>) is unread: they may stand for anything;
     * - not_well_formed: name => message, the XML files read (not the package document, not META-INF) that are not;
     * - sheets: name => EpubCss of each style sheet read; unread_sheets: name => reason, the style sheets not read;
     * - order: name => sort key, the spine first, then zip order (the Book Browser's Text order);
     * - skipped: [{path, reason}].
     *
     * @return array{
     *     files: array<string, array{bytes: string, kind: string, references: list<array<string, mixed>>}>,
     *     unread: array<string, string>, pages: array<string, true>, markup: array<string, EpubPageMarkup>,
     *     not_well_formed: array<string, string>, sheets: array<string, EpubCss>, unread_sheets: array<string, string>,
     *     order: array<string, array{int, int}>,
     *     skipped: list<array{path: string, reason: string}>, opf: ?string, positions: array<string, EpubTextPositions>,
     *     bytes: array<string, string>, inline_scripts: list<string>
     * } positions: the line starts of the files, found when first needed; bytes: the bytes of the files read
     */
    private function read(EpubWorkingCopy $copy, ?EpubPackage $package): array
    {
        $scan = $this->references->scan($copy, $package);
        $unread = [];
        $skipped = [];
        $unreadSheets = [];
        foreach ($scan['skipped'] as $file) {
            $unread[$file['path']] ??= $file['reason'];
            $skipped[] = $file;
            if (!isset($scan['unreadable'][$file['path']]) && EpubLinks::kindOf($file['path'], EpubTreeBuilder::mediaTypeOf($file['path'], $package), false) === EpubLinks::KIND_CSS) {
                $unreadSheets[$file['path']] = $file['reason'];
            }
        }
        $opf = $package?->opfPath;

        $order = [];
        $pages = [];
        foreach ($package?->spine ?? [] as $index => $itemref) {
            $path = $package->manifest[$itemref['idref']]['path'] ?? null;
            if ($path !== null && ($name = $copy->resolve($path)) !== null) {
                $order[$name] ??= [$index, 0];
                // A page of the spine is a page whatever its name ("ch1.xml" declared application/xml), but an image
                if (!self::isMedia($name, $package)) {
                    $pages[$name] = true;
                }
            }
        }
        foreach ($copy->getEntries() as $position => $entry) {
            $order[$entry['name']] ??= [PHP_INT_MAX, $position];
            if (self::isPage($entry['name'], $package)) {
                $pages[$entry['name']] = true;
            }
        }

        $files = $scan['files'];
        $markup = [];
        $notWellFormed = [];
        $sheets = [];
        $inlineScripts = [];
        $bytesOf = static fn (string $name): ?string => $files[$name]['bytes'] ?? $scan['unreadable'][$name]['bytes'] ?? null;
        foreach (array_keys($files + $scan['unreadable']) as $name) {
            $bytes = (string) $bytesOf($name);
            $kind = $files[$name]['kind'] ?? $scan['unreadable'][$name]['kind'];
            if ($kind === EpubLinks::KIND_CSS) {
                $sheets[$name] = EpubCss::read($bytes);
                continue;
            }
            if ($kind !== EpubLinks::KIND_XML || $name === $opf || str_starts_with($name, 'META-INF/')) {
                continue;
            }
            // Entities of its own (an internal DTD subset) may stand for anything in its attributes: neither the
            // patterns nor their decoding know them
            if (str_contains($bytes, '<!ENTITY') && !isset($unread[$name])) {
                $unread[$name] = 'It declares entities of its own (<!ENTITY>): its links, ids and classes are not read for sure.';
                $skipped[] = ['path' => $name, 'reason' => $unread[$name]];
            }
            $check = $this->checker->check((string) EpubText::decode($bytes)?->text);
            if (!$check['well_formed']) {
                $notWellFormed[$name] = $check['problems'][0]['message'] ?? 'Not well-formed.';
            }
            if (isset($pages[$name])) {
                try {
                    $markup[$name] = EpubPageMarkup::read($bytes);
                    if ($markup[$name]->inlineScripts > 0) {
                        $inlineScripts[] = $name;
                    }
                } catch (EpubReadException $e) {
                    if (!isset($unread[$name])) {
                        $unread[$name] = $e->getMessage();
                        $skipped[] = ['path' => $name, 'reason' => $e->getMessage()];
                    }
                }
            }
        }
        foreach ($scan['unreadable'] as $name => $file) {
            $unread[$name] ??= $file['reason'];
        }
        // A page the scan does not read (a spine item of a media type that is not XML)
        foreach (array_keys($pages) as $name) {
            if (!isset($markup[$name]) && !isset($unread[$name])) {
                $unread[$name] = sprintf('Not read: its links, ids and classes cannot be read (%s).', EpubTreeBuilder::mediaTypeOf($name, $package));
                $skipped[] = ['path' => $name, 'reason' => $unread[$name]];
            }
        }

        return [
            'files' => $files,
            'unread' => $unread,
            'pages' => $pages,
            'markup' => $markup,
            'inline_scripts' => $inlineScripts,
            'not_well_formed' => $notWellFormed,
            'sheets' => $sheets,
            'unread_sheets' => $unreadSheets,
            'order' => $order,
            'skipped' => $skipped,
            'opf' => $opf,
            'positions' => [],
            'bytes' => array_map(static fn (array $file): string => $file['bytes'], $files + $scan['unreadable']),
        ];
    }

    /**
     * The broken links: references to files the book does not have, and fragments their page does not have.
     *
     * @param array<string, mixed> $book read()'s
     *
     * @return array{broken: array{rows: list<array<string, mixed>>, total: int, capped: bool}, not_checked: array{rows: list<array<string, mixed>>, total: int, capped: bool}}
     */
    private function links(array &$book): array
    {
        $broken = [];
        $notChecked = [];
        $anchors = [];
        // The ids of a page, or why they are not known; null for a file whose fragments are not ids (an image...)
        $idsOf = function (string $name) use (&$book, &$anchors): array|string|null {
            if (!isset($book['pages'][$name])) {
                return null;
            }
            if (!array_key_exists($name, $anchors)) {
                $anchors[$name] = match (true) {
                    isset($book['unread'][$name]) => sprintf('"%s" could not be read', $name),
                    isset($book['not_well_formed'][$name]) => sprintf('"%s" is not well-formed', $name),
                    isset($book['markup'][$name]) => $book['markup'][$name]->ids,
                    default => sprintf('"%s" could not be read', $name),
                };
            }

            return $anchors[$name];
        };
        $fragment = function (string $source, int $offset, string $href, string $target, ?string $id) use (&$book, &$broken, &$notChecked, $idsOf): void {
            if ($id === null) {
                return;
            }
            $ids = $idsOf($target);
            if ($ids === null || (is_array($ids) && isset($ids[$id]))) {
                return;
            }
            $row = ['path' => $source, 'line' => 0, 'column' => 0, 'offset' => $offset, 'href' => $href, 'target' => $target];
            $where = $target === $source ? 'this file' : sprintf('"%s"', $target);
            if (is_string($ids)) {
                $notChecked[] = $row + ['reason' => 'not_checked', 'message' => sprintf('Link to "%s": not checked, %s.', $href, $ids)];
            } else {
                $broken[] = $row + ['reason' => 'missing_fragment', 'message' => sprintf('Link to "%s": %s has no element with the id "%s".', $href, $where, $id)];
            }
        };

        foreach ($book['files'] as $name => $file) {
            foreach ($file['references'] as $reference) {
                if ($reference['target'] === null) {
                    $broken[] = [
                        'path' => $name, 'line' => 0, 'column' => 0, 'offset' => $reference['offset'], 'href' => $reference['href'], 'target' => $reference['path'],
                        'reason' => 'missing_file', 'message' => sprintf('Link to "%s": the book has no file "%s".', $reference['href'], $reference['path']),
                    ];
                    continue;
                }
                $fragment($name, $reference['offset'], $reference['href'], $reference['target'], self::fragmentId($reference['suffix']));
            }
            foreach (($book['markup'][$name] ?? null)?->selfLinks ?? [] as $link) {
                $fragment($name, $link['offset'], $link['href'], $name, self::fragmentId($link['href']));
            }
        }

        return ['broken' => $this->capped($book, $broken), 'not_checked' => $this->capped($book, $notChecked)];
    }

    /**
     * The files that nothing uses. The uses start from the package document: the pages of the spine, the NCX (the
     * spine's toc, or any item of its media type), the nav, the cover image (cover-image, or EPUB 2's <meta
     * name="cover">), the guide, the <link>s of the package, an item named as the handler of a media type, the spine's
     * page-map. From each file used, its references are uses too, and so are the items its manifest item names as
     * fallback, fallback-style or media-overlay. The manifest and encryption.xml are no uses; mimetype, META-INF and
     * the package document are never listed.
     *
     * Not sure (certain false, with the files in unread) when a used file could not be read, is not well-formed, or is
     * a use of the package the scan does not read (a spine item of another media type than XML; not an image, a font,
     * audio or video), and when container.xml names other renditions, whose uses are not followed. A file nothing refers
     * to whose name (as a rename looks for it, EpubReferences) is in the bytes of a used text file is maybe used: a
     * reference the patterns do not see (image-set(), <body background>, longdesc, a script).
     *
     * @param array<string, mixed> $book read()'s
     *
     * @return array{
     *     available: bool, reason: ?string, certain: bool,
     *     unused: list<array{path: string, media_type: string, size: int, referenced_by: list<string>}>,
     *     maybe_used: list<array{path: string, media_type: string, size: int, referenced_by: list<string>, mentioned_by: list<string>}>,
     *     unread: list<array{path: string, reason: string}>
     * }
     */
    private function unusedFiles(EpubWorkingCopy $copy, ?EpubPackage $package, array $book): array
    {
        if ($package === null) {
            return ['available' => false, 'reason' => 'The package document does not parse: without its spine, what the book uses is not known.', 'certain' => false, 'unused' => [], 'maybe_used' => [], 'unread' => []];
        }
        $item = static fn (string $id): ?string => isset($package->manifest[$id]) ? $copy->resolve($package->manifest[$id]['path']) : null;
        $href = static function (string $href) use ($copy, $package): ?string {
            [$path] = EpubLinks::target($package->getOpfDir(), $href);

            return $path === '' ? null : $copy->resolve($path);
        };
        $query = static function (string $path) use ($package): array {
            $found = [];
            foreach ($package->xpath->query($path) ?: [] as $node) {
                $found[] = trim((string) $node->nodeValue);
            }

            return $found;
        };
        $root = '/*[local-name()="package"]';

        $roots = [];
        foreach ($package->spine as $itemref) {
            $roots[] = $item($itemref['idref']);
        }
        $roots[] = $package->spineTocId !== null ? $item($package->spineTocId) : null;
        foreach ($package->manifest as $id => $manifestItem) {
            if ($manifestItem['media_type'] === self::NCX_MEDIA_TYPE || array_intersect(['nav', 'cover-image'], $manifestItem['properties']) !== []) {
                $roots[] = $item($id);
            }
        }
        if ($package->metadata !== null) {
            foreach ($package->xpath->query('.//*[local-name()="meta"][@name="cover"]/@content', $package->metadata) ?: [] as $content) {
                $roots[] = $item(trim((string) $content->nodeValue));
            }
        }
        foreach ($query($root . '/*[local-name()="guide"]/*[local-name()="reference"]/@href') as $value) {
            $roots[] = $href($value);
        }
        foreach ($query($root . '//*[local-name()="link"]/@href') as $value) {
            $roots[] = $href($value);
        }
        foreach ($query($root . '/*[local-name()="bindings"]/*[local-name()="mediaType"]/@handler') as $id) {
            $roots[] = $item($id);
        }
        foreach ($query($root . '/*[local-name()="spine"]/@page-map') as $id) {
            $roots[] = $item($id);
        }

        // Who uses whom: the references of the files (not the package document's manifest, nor encryption.xml), and
        // the fallbacks and media overlays of the manifest
        $uses = [];
        foreach ($book['files'] as $name => $file) {
            if ($name === $package->opfPath || $name === EpubEncryption::PATH || str_starts_with($name, 'META-INF/')) {
                continue;
            }
            foreach ($file['references'] as $reference) {
                if ($reference['target'] !== null && $reference['target'] !== $name) {
                    $uses[$name][$reference['target']] = true;
                }
            }
        }
        foreach ($package->xpath->query($root . '/*[local-name()="manifest"]/*[local-name()="item"]') ?: [] as $element) {
            /** @var \DOMElement $element */
            $from = $item($element->getAttribute('id'));
            foreach (['fallback', 'fallback-style', 'media-overlay'] as $attribute) {
                $to = $element->hasAttribute($attribute) ? $item(trim($element->getAttribute($attribute))) : null;
                if ($from !== null && $to !== null && $to !== $from) {
                    $uses[$from][$to] = true;
                }
            }
        }

        $used = [];
        $queue = array_values(array_filter($roots, static fn (?string $name): bool => $name !== null));
        while ($queue !== []) {
            $name = array_pop($queue);
            if (isset($used[$name])) {
                continue;
            }
            $used[$name] = true;
            foreach (array_keys($uses[$name] ?? []) as $target) {
                if (!isset($used[$target])) {
                    $queue[] = $target;
                }
            }
        }

        // A used file that was not read, or that is not well-formed, may refer to any file
        $unread = [];
        foreach ($book['unread'] + $book['not_well_formed'] as $name => $reason) {
            if (isset($used[$name]) && $name !== EpubEncryption::PATH) {
                $unread[] = ['path' => $name, 'reason' => isset($book['unread'][$name]) ? $book['unread'][$name] : sprintf('Not well-formed: %s', $reason)];
            }
        }
        // So may a use of the package that the scan does not read (an item of the spine in another format)
        foreach (array_unique(array_filter($roots, static fn (?string $name): bool => $name !== null)) as $name) {
            if (!isset($book['files'][$name]) && !isset($book['unread'][$name]) && !self::isMedia($name, $package)) {
                $unread[] = ['path' => $name, 'reason' => sprintf('Not read: the links of a file of type %s cannot be read.', EpubTreeBuilder::mediaTypeOf($name, $package))];
            }
        }
        // The files the other renditions of the book use are not followed
        $renditions = self::renditionCount($copy);
        if ($renditions > 1) {
            $unread[] = ['path' => 'META-INF/container.xml', 'reason' => sprintf('The book has %d renditions: only the first one is followed.', $renditions)];
        }

        $candidates = [];
        foreach ($copy->getEntries() as $entry) {
            $name = $entry['name'];
            if (!isset($used[$name]) && $name !== 'mimetype' && !str_starts_with($name, 'META-INF/') && $name !== $package->opfPath) {
                $candidates[] = $name;
            }
        }
        [$mentions, $unreadSources] = $this->mentions($copy, $package, $book, $candidates, array_keys($used));
        array_push($unread, ...$unreadSources);

        $unused = [];
        $maybeUsed = [];
        foreach ($candidates as $name) {
            $referencedBy = [];
            foreach ($uses as $from => $targets) {
                if (isset($targets[$name])) {
                    $referencedBy[] = (string) $from;
                }
            }
            $size = @filesize($copy->pathOf($name));
            $row = [
                'path' => $name,
                'media_type' => EpubTreeBuilder::mediaTypeOf($name, $package),
                'size' => $size === false ? 0 : $size,
                'referenced_by' => $referencedBy,
            ];
            if (isset($mentions[$name])) {
                $maybeUsed[] = $row + ['mentioned_by' => $mentions[$name]];
            } else {
                $unused[] = $row;
            }
        }

        return ['available' => true, 'reason' => null, 'certain' => $unread === [], 'unused' => $unused, 'maybe_used' => $maybeUsed, 'unread' => $unread];
    }

    /**
     * Which candidates a used text file names where no pattern sees a reference: the forms in which a rename looks for
     * a file name (EpubReferences: the file name as it is, in NFD, URL-encoded as relativeHref() writes it and fully,
     * each of those XML-escaped), without letter case (ASCII), in the bytes of every used text file but the package
     * document and META-INF (scripts included). A used text file that cannot be read for this is unread.
     *
     * @param array<string, mixed> $book       read()'s
     * @param list<string>         $candidates
     * @param list<string>         $used
     *
     * @return array{array<string, list<string>>, list<array{path: string, reason: string}>} candidate => the used files
     *   that name it; the used text files not read
     */
    private function mentions(EpubWorkingCopy $copy, EpubPackage $package, array $book, array $candidates, array $used): array
    {
        // form (lower case) => candidates
        $forms = [];
        foreach ($candidates as $name) {
            foreach (EpubReferences::mentionForms([$name]) as $form) {
                $forms[strtolower($form)][] = $name;
            }
        }
        $mentions = [];
        $unread = [];
        if ($forms === []) {
            return [$mentions, $unread];
        }
        foreach ($used as $source) {
            if ($source === $package->opfPath || str_starts_with($source, 'META-INF/') || !EpubTreeBuilder::isTextEntry($source, $package)) {
                continue;
            }
            $bytes = $book['bytes'][$source] ?? null;
            if ($bytes === null && !isset($book['unread'][$source])) {
                try {
                    $bytes = $copy->read($source);
                } catch (EpubReadException $e) {
                    $unread[] = ['path' => $source, 'reason' => $e->getMessage()];
                }
            }
            if ($bytes === null) {
                continue;
            }
            $lower = strtolower($bytes);
            foreach ($forms as $form => $names) {
                if (str_contains($lower, (string) $form)) {
                    foreach ($names as $name) {
                        $mentions[$name][$source] = true;
                    }
                }
            }
        }

        return [array_map(static fn (array $sources): array => array_keys($sources), $mentions), $unread];
    }

    /**
     * How many renditions (rootfile elements) META-INF/container.xml names: 1 when it cannot be read (the package
     * document was found through it all the same).
     */
    private static function renditionCount(EpubWorkingCopy $copy): int
    {
        try {
            $bytes = $copy->read('META-INF/container.xml');
            if ($bytes === null) {
                return 1;
            }
            $xpath = new \DOMXPath(EpubPackageReader::loadXml($bytes, 'META-INF/container.xml'));

            return max(1, (int) $xpath->evaluate('count(//*[local-name()="rootfile"])'));
        } catch (EpubReadException) {
            return 1;
        }
    }

    /**
     * The classes the selectors mention that no page uses, and those pages use that no selector mentions.
     *
     * @param array<string, mixed> $book read()'s
     *
     * @return array<string, mixed>
     */
    private function classes(array &$book): array
    {
        $used = $this->usedClasses($book);
        // class => path => offset of its first mention, in the style sheets and the <style> elements
        $defined = [];
        $styleProblems = [];
        foreach ($this->styleSheets($book) as [$name, $sheet, $base]) {
            foreach ($sheet->getClasses() as $class) {
                $defined[$class['name']][$name] ??= $base + $class['offset'];
            }
            foreach ($sheet->getProblems() as $problem) {
                [$line, $column] = $this->position($book, $name, $base + $problem['offset']);
                $styleProblems[] = ['path' => $name, 'line' => $line, 'column' => $column, 'message' => $problem['message']];
            }
        }

        $unused = [];
        foreach ($defined as $class => $files) {
            if (isset($used[$class])) {
                continue;
            }
            foreach ($files as $name => $offset) {
                $unused[] = ['class' => (string) $class, 'path' => $name, 'line' => 0, 'column' => 0, 'offset' => $offset];
            }
        }
        $undefined = [];
        foreach ($used as $class => $pages) {
            if (isset($defined[$class])) {
                continue;
            }
            foreach ($pages as $name => ['offset' => $offset, 'count' => $count]) {
                $undefined[] = ['class' => (string) $class, 'path' => $name, 'line' => 0, 'column' => 0, 'offset' => $offset, 'count' => $count];
            }
        }

        $unread = $this->unreadPages($book);
        $removable = 0;
        if ($unread === []) {
            foreach ($this->cleanups($book, $used) as $cleanup) {
                $removable += self::countRules($cleanup['removed'] ?? []);
            }
        }

        return [
            'unused' => $this->capped($book, $unused),
            'undefined' => $this->capped($book, $undefined),
            'defined' => count($defined),
            'used' => count($used),
            'certain' => $unread === [],
            'unread' => $unread,
            'style_problems' => $styleProblems,
            'removable_rules' => $removable,
        ];
    }

    /**
     * The classes the pages use: class => page => the offset of its first use and how many times.
     *
     * @param array<string, mixed> $book read()'s
     *
     * @return array<string, array<string, array{offset: int, count: int}>>
     */
    private function usedClasses(array $book): array
    {
        $used = [];
        foreach ($book['markup'] as $name => $markup) {
            foreach ($markup->classes as $class) {
                $used[$class['name']][$name] ??= ['offset' => $class['offset'], 'count' => 0];
                ++$used[$class['name']][$name]['count'];
            }
        }

        return $used;
    }

    /**
     * The pages whose classes are not known for sure: not read, or not well-formed.
     *
     * @param array<string, mixed> $book read()'s
     *
     * @return list<array{path: string, reason: string}>
     */
    private function unreadPages(array $book): array
    {
        $unread = [];
        foreach (array_keys($book['pages']) as $name) {
            if (isset($book['unread'][$name])) {
                $unread[] = ['path' => $name, 'reason' => $book['unread'][$name]];
            } elseif (isset($book['not_well_formed'][$name])) {
                $unread[] = ['path' => $name, 'reason' => sprintf('Not well-formed: %s', $book['not_well_formed'][$name])];
            } elseif (!isset($book['markup'][$name])) {
                $unread[] = ['path' => $name, 'reason' => 'Not read.'];
            }
        }

        return $unread;
    }

    /**
     * The classes the pages use, for the cleanup: only when every page was read and is well-formed.
     *
     * @param array<string, mixed> $book read()'s
     *
     * @return array<string, mixed> class => anything
     *
     * @throws EditorException
     */
    private function surelyUsedClasses(array $book): array
    {
        $unread = $this->unreadPages($book);
        if ($unread !== []) {
            throw new EditorException(sprintf(
                'The unused rules cannot be removed while %d page(s) cannot be read or are not well-formed (first "%s": %s): the classes they use are not known.',
                count($unread),
                $unread[0]['path'],
                rtrim($unread[0]['reason'], '.'),
            ));
        }

        return $this->usedClasses($book);
    }

    /**
     * The cleanup of each style sheet of the book, in the order of the files: {bytes, removed: [{selector, offset}]},
     * or {reason} when it cannot be cleaned. A style sheet without unused rules is left out, unless $all.
     *
     * @param array<string, mixed> $book read()'s
     * @param array<string, mixed> $used class => anything, the classes the pages use
     *
     * @return array<string, array{bytes?: string, removed?: list<array{selector: string, offset: int}>, reason?: string}>
     */
    private function cleanups(array $book, array $used, bool $all = false): array
    {
        $cleanups = [];
        foreach ($book['unread_sheets'] as $name => $reason) {
            $cleanups[$name] = ['reason' => sprintf('Not read: %s', $reason)];
        }
        foreach ($book['sheets'] as $name => $sheet) {
            $problem = $sheet->getProblems()[0] ?? null;
            if ($problem !== null) {
                $cleanups[$name] = ['reason' => sprintf('CSS reads it with errors (line %d: %s): it is left as it is.', (new EpubTextPositions($book['bytes'][$name]))->line($problem['offset']), rtrim($problem['message'], '.'))];
                continue;
            }
            [$bytes, $removed] = $sheet->withoutUnusedRules(static fn (string $class): bool => !isset($used[$class]));
            if ($removed !== [] || $all) {
                $cleanups[$name] = ['bytes' => $bytes, 'removed' => $removed];
            }
        }
        uksort($cleanups, static fn (string $a, string $b): int => ($book['order'][$a] ?? [PHP_INT_MAX, PHP_INT_MAX]) <=> ($book['order'][$b] ?? [PHP_INT_MAX, PHP_INT_MAX]));

        return $cleanups;
    }

    /**
     * How many rules a cleanup removes: its entries but the blocks left empty ("@media print").
     *
     * @param list<array{selector: string, offset: int}> $removed
     */
    private static function countRules(array $removed): int
    {
        return count(array_filter($removed, static fn (array $entry): bool => !str_starts_with($entry['selector'], '@')));
    }

    /**
     * Every piece of CSS with selectors: the style sheets, and the <style> elements of the pages (with the offset of
     * their content in the page).
     *
     * @param array<string, mixed> $book read()'s
     *
     * @return \Generator<array{string, EpubCss, int}> [path, sheet, offset of the sheet in the file]
     */
    private function styleSheets(array $book): \Generator
    {
        foreach ($book['sheets'] as $name => $sheet) {
            yield [$name, $sheet, 0];
        }
        foreach ($book['markup'] as $name => $markup) {
            foreach ($markup->styles as [$start, $end]) {
                yield [$name, EpubCss::read(EpubPageMarkup::styleCss($book['bytes'][$name], $start, $end)), $start];
            }
        }
    }

    /**
     * The script files of the book: they may load files, or set classes, by names no report can see.
     *
     * @return list<string>
     */
    private function scripts(EpubWorkingCopy $copy, ?EpubPackage $package): array
    {
        $scripts = [];
        foreach ($copy->getEntries() as $entry) {
            $mediaType = EpubTreeBuilder::mediaTypeOf($entry['name'], $package);
            if (in_array(strtolower(pathinfo($entry['name'], PATHINFO_EXTENSION)), ['js', 'mjs'], true) || str_contains($mediaType, 'javascript') || str_contains($mediaType, 'ecmascript')) {
                $scripts[] = $entry['name'];
            }
        }

        return $scripts;
    }

    /**
     * Rows sorted by file (the spine first, then zip order) and byte offset, at most MAX_ROWS, each with the line and
     * column of its offset (which it loses). Only the rows kept are placed, in the order of their file: on a page of
     * megabytes written on one line, each column is counted from the one before (EpubTextPositions).
     *
     * @param array<string, mixed>       $book read()'s
     * @param list<array<string, mixed>> $rows with path and offset
     *
     * @return array{rows: list<array<string, mixed>>, total: int, capped: bool}
     */
    private function capped(array &$book, array $rows): array
    {
        $order = $book['order'];
        usort($rows, static fn (array $a, array $b): int => [$order[$a['path']] ?? [PHP_INT_MAX, PHP_INT_MAX], $a['offset']]
            <=> [$order[$b['path']] ?? [PHP_INT_MAX, PHP_INT_MAX], $b['offset']]);
        $kept = array_slice($rows, 0, self::MAX_ROWS);
        foreach ($kept as &$row) {
            [$row['line'], $row['column']] = $this->position($book, $row['path'], $row['offset']);
            unset($row['offset']);
        }
        unset($row);

        return ['rows' => $kept, 'total' => count($rows), 'capped' => count($rows) > self::MAX_ROWS];
    }

    /**
     * The line and column of a byte offset of a file, as the editor shows them.
     *
     * @param array<string, mixed> $book read()'s, which keeps the line starts of each file
     *
     * @return array{int, int}
     */
    private function position(array &$book, string $name, int $offset): array
    {
        $book['positions'][$name] ??= new EpubTextPositions($book['bytes'][$name] ?? '');

        return $book['positions'][$name]->position($offset);
    }

    /**
     * The id a "#fragment" names, percent-decoded; null when there is none to look for: no fragment, an empty one,
     * "#top" (the top of the page in a browser when no element has that id), or a fragment that is not an id (an EPUB
     * CFI, an XPointer, an SVG view, a media fragment such as "t=10").
     */
    private static function fragmentId(string $suffix): ?string
    {
        $hash = strpos($suffix, '#');
        if ($hash === false) {
            return null;
        }
        $id = rawurldecode(substr($suffix, $hash + 1));
        if ($id === '' || strcasecmp($id, 'top') === 0 || preg_match('/^[\w-]+\(|^(?:t|xywh|track|id|page)=/i', $id)) {
            return null;
        }

        return $id;
    }

    /**
     * Whether an entry is a page whose ids and classes the reports read: an XHTML file or an SVG image.
     */
    private static function isPage(string $name, ?EpubPackage $package): bool
    {
        return XmlWellFormednessChecker::isXhtmlEntry($name, $package)
            || EpubTreeBuilder::mediaTypeOf($name, $package) === 'image/svg+xml'
            || strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'svg';
    }

    /**
     * Whether an entry is an image (not SVG), a font, audio or video: a file that refers to no other and uses no class.
     */
    private static function isMedia(string $name, ?EpubPackage $package): bool
    {
        $group = EpubTreeBuilder::groupOfName($name);
        $mediaType = EpubTreeBuilder::mediaTypeOf($name, $package);
        if ($mediaType === 'image/svg+xml' || strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'svg') {
            return false;
        }

        return str_starts_with($mediaType, 'image/') || str_starts_with($mediaType, 'audio/') || str_starts_with($mediaType, 'video/')
            || str_contains($mediaType, 'font') || str_contains($mediaType, 'opentype')
            || in_array($group, [EpubTreeBuilder::GROUP_IMAGES, EpubTreeBuilder::GROUP_FONTS, EpubTreeBuilder::GROUP_AUDIO, EpubTreeBuilder::GROUP_VIDEO], true);
    }
}
