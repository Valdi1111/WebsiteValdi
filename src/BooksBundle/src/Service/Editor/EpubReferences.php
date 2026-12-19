<?php

namespace App\BooksBundle\Service\Editor;

use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Model\Epub\EpubEncryption;
use App\BooksBundle\Model\Epub\EpubLinks;
use App\BooksBundle\Model\Epub\EpubPackage;
use App\BooksBundle\Model\Epub\EpubText;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;

/**
 * The references between the files of a working copy (README §6.10), from EpubLinks:
 * - referencesTo(): what still points to files about to be deleted (shown before a delete);
 * - planRename(): the edits a rename makes, file by file: the references to the renamed files, and the relative
 *   references of a file that moves to another folder. Each edit replaces the bytes of one href and nothing else.
 *
 * Only the text files that may refer to others are read (XHTML, the package document, the NCX, SVG, SMIL, CSS,
 * META-INF/encryption.xml). A file that is not UTF-8 is not read: it is reported in skipped.
 */
class EpubReferences
{
    public function __construct(private readonly XmlWellFormednessChecker $checker)
    {
    }

    /**
     * The references of every file that may have some, with the entry each one designates (EpubWorkingCopy::resolve(),
     * null when the book has no such file).
     *
     * @param array<string, true> $except names of entries not to read
     *
     * @return array{
     *     files: array<string, array{bytes: string, kind: string, references: list<array<string, mixed>>}>,
     *     skipped: list<array{path: string, reason: string}>,
     *     unreadable: array<string, array{bytes: string, kind: string, reason: string}>
     * } unreadable: the UTF-8 files whose links the patterns could not read (also in skipped)
     */
    public function scan(EpubWorkingCopy $copy, ?EpubPackage $package, array $except = []): array
    {
        $files = [];
        $skipped = [];
        $unreadable = [];
        foreach ($copy->getEntries() as $entry) {
            $name = $entry['name'];
            if (isset($except[$name]) || !EpubTreeBuilder::isTextEntry($name, $package)) {
                continue;
            }
            $kind = EpubLinks::kindOf($name, EpubTreeBuilder::mediaTypeOf($name, $package), XmlWellFormednessChecker::isXmlEntry($name, $package));
            if ($kind === null) {
                continue;
            }
            try {
                $bytes = $copy->read($name);
            } catch (EpubReadException $e) {
                $skipped[] = ['path' => $name, 'reason' => $e->getMessage()];
                continue;
            }
            if ($bytes === null) {
                $skipped[] = ['path' => $name, 'reason' => 'The file is missing from the working copy.'];
                continue;
            }
            if (!mb_check_encoding($bytes, 'UTF-8')) {
                $skipped[] = ['path' => $name, 'reason' => 'Not UTF-8: its links were not read.'];
                continue;
            }
            try {
                $references = EpubLinks::find($bytes, $name, $kind);
            } catch (EpubReadException $e) {
                $skipped[] = ['path' => $name, 'reason' => $e->getMessage()];
                $unreadable[$name] = ['bytes' => $bytes, 'kind' => $kind, 'reason' => $e->getMessage()];
                continue;
            }
            foreach ($references as &$reference) {
                $reference['target'] = $copy->resolve($reference['path']);
            }
            unset($reference);
            $files[$name] = ['bytes' => $bytes, 'kind' => $kind, 'references' => $references];
        }

        return ['files' => $files, 'skipped' => $skipped, 'unreadable' => $unreadable];
    }

    /**
     * The references left in the other files to the entries $names: the links, images, style sheets and entries of
     * the table of contents a delete leaves pointing nowhere. The package document is not read (a delete removes its
     * references), nor the landmarks of the navigation document (removed too).
     *
     * @param list<string> $names entry names
     *
     * @return array{references: list<array{path: string, line: int, href: string, target: string}>, skipped: list<array{path: string, reason: string}>}
     */
    public function referencesTo(EpubWorkingCopy $copy, ?EpubPackage $package, array $names): array
    {
        $targets = array_fill_keys($names, true);
        // The delete removes their references from the package document and encryption.xml itself
        $except = $targets + [EpubEncryption::PATH => true];
        if ($package !== null) {
            $except[$package->opfPath] = true;
        }
        $navPath = self::navPath($copy, $package);
        $scan = $this->scan($copy, $package, $except);

        $references = [];
        foreach ($scan['files'] as $name => $file) {
            $landmarks = $name === $navPath ? self::landmarksRanges($file['bytes']) : [];
            foreach ($file['references'] as $reference) {
                if ($reference['target'] === null || !isset($targets[$reference['target']])) {
                    continue;
                }
                foreach ($landmarks as [$start, $end]) {
                    if ($reference['offset'] >= $start && $reference['offset'] < $end) {
                        continue 2;
                    }
                }
                $references[] = ['path' => $name, 'line' => $reference['line'], 'href' => $reference['href'], 'target' => $reference['target']];
            }
        }

        return ['references' => $references, 'skipped' => $scan['skipped']];
    }

    /**
     * The edits of a rename (or a move): in every file, the references to a renamed entry get its new path, and in
     * a file that moves to another folder, its relative references get the path from the new folder. Paths are
     * written with EpubPackage::relativeHref(), the "#fragment" kept as written; the other bytes stay as they are.
     *
     * Every XML file involved must be well-formed, since the patterns of EpubLinks are only sure there: a broken
     * tag may hide a reference from them. Involved: the files to change, the files that move, and the files whose
     * bytes name a renamed file (its file name as it is, URL-encoded or XML-escaped, in any letter case) even where
     * no reference was found. The others come back in not_well_formed, and the rename must not be made; so do the
     * files that name one but whose links the patterns could not read.
     *
     * @param array<string, string> $renames entry name => new name
     *
     * @return array{
     *     edits: array<string, list<array{int, int, string}>>,
     *     files: list<array{path: string, references: int}>,
     *     not_well_formed: list<array{path: string, line: ?int, message: string}>,
     *     skipped: list<array{path: string, reason: string}>
     * } edits: entry name => [offset, length, bytes]; files: each file changed with its number of references
     */
    public function planRename(EpubWorkingCopy $copy, ?EpubPackage $package, array $renames): array
    {
        $scan = $this->scan($copy, $package);
        $mentions = self::mentionForms(array_keys($renames));
        $edits = [];
        $files = [];
        $notWellFormed = [];
        foreach ($scan['unreadable'] as $name => $file) {
            if (isset($renames[$name]) || self::mentions($file['bytes'], $mentions)) {
                $notWellFormed[] = ['path' => $name, 'line' => null, 'message' => $file['reason']];
            }
        }
        foreach ($scan['files'] as $name => $file) {
            $encryption = $file['kind'] === EpubLinks::KIND_ENCRYPTION;
            $fromDir = $encryption ? '' : EpubPackage::dirname($name);
            $toDir = $encryption ? '' : EpubPackage::dirname($renames[$name] ?? $name);
            foreach ($file['references'] as $reference) {
                $target = $reference['target'];
                if ($target !== null && isset($renames[$target])) {
                    $newTarget = $renames[$target];
                } elseif ($toDir !== $fromDir) {
                    // The file moves: its link must still reach the same file (or the same missing one)
                    $newTarget = $target ?? $reference['path'];
                    if (EpubLinks::target($toDir, $reference['href'])[0] === $newTarget) {
                        continue;
                    }
                } else {
                    continue;
                }
                $edits[$name][] = [$reference['offset'], $reference['length'], EpubLinks::encode($reference, EpubPackage::relativeHref($toDir, $newTarget) . $reference['suffix'])];
            }
            if (isset($edits[$name])) {
                $files[] = ['path' => $name, 'references' => count($edits[$name])];
            }
            $involved = isset($edits[$name]) || $toDir !== $fromDir || self::mentions($file['bytes'], $mentions);
            if ($involved && $file['kind'] !== EpubLinks::KIND_CSS) {
                $result = $this->checker->check((string) EpubText::decode($file['bytes'])?->text);
                if (!$result['well_formed']) {
                    $first = $result['problems'][0] ?? null;
                    $notWellFormed[] = ['path' => $name, 'line' => $first['line'] ?? null, 'message' => $first['message'] ?? 'Not well-formed.'];
                }
            }
        }

        return ['edits' => $edits, 'files' => $files, 'not_well_formed' => $notWellFormed, 'skipped' => $scan['skipped']];
    }

    /**
     * The forms in which a file may name these files (the renamed ones, or those the reports would call unused,
     * BookReports): each file name as it is, in NFD, URL-encoded (as relativeHref() writes it, without the "./" it puts
     * before a name with a colon, and fully), and each of those XML-escaped. Compared without letter case.
     *
     * @param list<string> $names
     *
     * @return list<string>
     */
    public static function mentionForms(array $names): array
    {
        $forms = [];
        foreach ($names as $name) {
            $base = basename($name);
            foreach ([$base, (string) \Normalizer::normalize($base, \Normalizer::FORM_D), preg_replace('~^\./~', '', EpubPackage::relativeHref('', $base)), rawurlencode($base)] as $form) {
                $forms[] = $form;
                $forms[] = htmlspecialchars($form, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            }
        }

        return array_values(array_unique(array_filter($forms, static fn (string $form): bool => $form !== '')));
    }

    /**
     * @param list<string> $forms mentionForms()
     */
    private static function mentions(string $bytes, array $forms): bool
    {
        foreach ($forms as $form) {
            if (stripos($bytes, $form) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Replaces byte ranges of a file.
     *
     * @param list<array{int, int, string}> $edits [offset, length, bytes], not overlapping
     */
    public static function apply(string $bytes, array $edits): string
    {
        usort($edits, static fn (array $a, array $b): int => $b[0] <=> $a[0]);
        foreach ($edits as [$offset, $length, $replacement]) {
            $bytes = substr_replace($bytes, $replacement, $offset, $length);
        }

        return $bytes;
    }

    /**
     * The navigation document of an EPUB 3 book (the manifest item with the "nav" property), as an entry name.
     */
    public static function navPath(EpubWorkingCopy $copy, ?EpubPackage $package): ?string
    {
        foreach ($package?->manifest ?? [] as $item) {
            if (in_array('nav', $item['properties'], true)) {
                return $copy->resolve($item['path']);
            }
        }

        return null;
    }

    /**
     * The byte ranges of the <nav epub:type="landmarks"> elements of a navigation document.
     *
     * @return list<array{int, int}>
     */
    private static function landmarksRanges(string $bytes): array
    {
        $ranges = [];
        if (preg_match_all('~<(?:[\w.\-]+:)?nav\b[^>]*\b[\w.\-]*:?type\s*=\s*(["\'])[^"\']*\blandmarks\b[^"\']*\1[^>]*>.*?</(?:[\w.\-]+:)?nav\s*>~si', $bytes, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as [$text, $offset]) {
                $ranges[] = [$offset, $offset + strlen($text)];
            }
        }

        return $ranges;
    }
}
