<?php

namespace App\BooksBundle\Service\Editor;

use App\BooksBundle\Exception\EditorConflictException;
use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Model\Api\EditorMetadataInput;
use App\BooksBundle\Model\Epub\EpubEncryption;
use App\BooksBundle\Model\Epub\EpubFontObfuscation;
use App\BooksBundle\Model\Epub\EpubPackage;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;
use App\BooksBundle\Model\Epub\EpubXmlFile;
use App\BooksBundle\Model\Epub\EpubXmlNodes;
use Psr\Clock\ClockInterface;

/**
 * The metadata of the package document of a working copy, for the metadata editor (README §6.12): read() gives them
 * as the editor shows them, write() changes the package document so that it says what the editor sent back.
 *
 * The values are read as EpubMetadataExtractor reads them when the book is saved (the main title, a role from opf:role
 * or from a "role" refinement, the creators in display-seq order, the publication date, the series from
 * belongs-to-collection or calibre:series), but whole: not cut, not collapsed, every contributor.
 *
 * write() changes only what changed, in place, and keeps the rest of the file as it was:
 * - each element of a list (creators, contributors, languages, subjects, identifiers) is matched by the "index" read()
 *   gave it, so its other attributes and refinements stay; a new entry is a new element, written after the entry
 *   before it; an element not sent back is removed with the metas that refine it;
 * - a value is written in the form the element already has (an opf:role attribute stays an attribute, a "role"
 *   refinement stays a refinement); an element with neither gets the form of its EPUB version (refinements in EPUB 3,
 *   opf: attributes in EPUB 2);
 * - unknown metas, other titles, the other refinements and the order of the file are left as they are;
 * - the identifier the package names as unique-identifier cannot be removed, and no change may alter the keys of
 *   obfuscated fonts (README §6.7): they would no longer be readable; when its value changes, the dtb:uid of the
 *   NCX, which repeats it, is changed in the same write;
 * - in an EPUB 3 book, a change also sets dcterms:modified to the current time: the specification asks for it at
 *   every change of the publication (with the unique identifier it tells the releases apart), and the library reads
 *   its "modified" date from it at the next Save. A request that changes nothing writes nothing.
 */
class EpubMetadataEditor
{
    /**
     * W3CDTF, the date format of dc:date: a year, a month, a day, optionally a time. The groups are the parts isDate()
     * checks: year, month, day, hours, minutes, seconds, offset hours, offset minutes.
     */
    public const string DATE_PATTERN = '/^(\d{4})(?:-(\d{2})(?:-(\d{2})(?:T(\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(?:Z|[+-](\d{2}):(\d{2}))?)?)?)?$/';
    /** A BCP 47 language tag, loosely ("en", "pt-BR", "zh-Hant-TW") */
    public const string LANGUAGE_PATTERN = '/^[A-Za-z]{1,8}(-[A-Za-z0-9]{1,8})*$/';
    /** A MARC relator code ("aut"), or a code of another scheme */
    public const string ROLE_PATTERN = '/^[A-Za-z0-9:._-]{1,50}$/';
    /** The volume in a series as the library stores it: 0 to 9999, at most two decimals */
    public const string SERIES_INDEX_PATTERN = '/^\d{1,4}(\.\d{1,2})?$/';

    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    public function __construct(private readonly ClockInterface $clock)
    {
    }

    /**
     * The metadata as the editor shows them: {etag, opf_path, version, epub3, title, creators, contributors,
     * languages, publisher, date, description, subjects, identifiers, rights, series, series_index, modified,
     * font_obfuscation: {idpf, adobe}}. A person is {index, name, role, file_as}, a language or a subject
     * {index, value}, an identifier {index, value, scheme, id, unique, locked} (locked: changing it would break the
     * obfuscated fonts).
     *
     * @throws EditorException when the package document does not parse or is not UTF-8
     */
    public function read(EpubWorkingCopy $copy, ?EpubPackage $package): array
    {
        [$package, $name] = $this->packageDocument($copy, $package);

        return $this->model($copy, $package, $name);
    }

    /**
     * Writes the metadata the editor sent back into the package document, and answers them as read() does.
     *
     * @throws EditorConflictException when the package document changed since it was read (REASON_ETAG)
     * @throws EditorException         a value in a wrong format, the unique identifier removed, a font key changed, the
     *                                 unique identifier changed in a book whose NCX cannot be loaded
     */
    public function write(EpubWorkingCopy $copy, ?EpubPackage $package, EditorMetadataInput $input): array
    {
        [$package, $name] = $this->packageDocument($copy, $package);
        if ($copy->currentSha1($name) !== $input->etag) {
            throw new EditorConflictException(EditorConflictException::REASON_ETAG, sprintf('"%s" changed since the metadata were read: read them again.', $name));
        }
        $file = EpubXmlFile::load($copy, $name);
        $metadata = $this->metadataElement($file);
        $epub3 = $package->isEpub3();
        $algorithms = $this->obfuscationAlgorithms($copy);
        $keys = $this->fontKeys($package, $file, $algorithms);
        $uid = $this->uniqueValue($package, $file, $metadata);

        $this->writeTitle($file, $metadata, (string) self::clean($input->title));
        $this->writePeople($file, $metadata, $epub3, 'creator', $input->creators);
        $this->writePeople($file, $metadata, $epub3, 'contributor', $input->contributors);
        $this->writeValues($file, $metadata, 'language', $input->languages, self::LANGUAGE_PATTERN, '"%s" is not a language tag (en, pt-BR...).');
        $this->writeSingle($file, $metadata, 'publisher', $this->dc($file, $metadata, 'publisher')[0] ?? null, self::clean($input->publisher));
        $this->writeSingle($file, $metadata, 'date', $this->publicationDate($file, $metadata), self::clean($input->date), self::isDate(...), '"%s" is not a date written YYYY, YYYY-MM or YYYY-MM-DD.');
        $this->writeSingle($file, $metadata, 'description', $this->dc($file, $metadata, 'description')[0] ?? null, self::clean($input->description));
        $this->writeValues($file, $metadata, 'subject', $input->subjects);
        $this->writeIdentifiers($file, $metadata, $package, $epub3, $input->identifiers);
        $this->writeSingle($file, $metadata, 'rights', $this->dc($file, $metadata, 'rights')[0] ?? null, self::clean($input->rights));
        $this->writeSeries($file, $metadata, $epub3, self::clean($input->series), self::clean($input->seriesIndex));

        if ($file->isChanged()) {
            if ($this->fontKeys($package, $file, $algorithms) !== $keys) {
                throw new EditorException('This change would alter the identifier the obfuscated fonts of the book are keyed on: they would no longer be readable. Keep that identifier as it is.');
            }
            $newUid = $this->uniqueValue($package, $file, $metadata);
            $ncx = $newUid !== null && $newUid !== $uid ? $this->ncxWithUid($copy, $package, $newUid) : null;
            if ($epub3) {
                $this->touchModified($file, $metadata);
            }
            $file->save($copy);
            $ncx?->save($copy);
        }

        return $this->model($copy, $package, $name);
    }

    /**
     * @return array{0: EpubPackage, 1: string} the package and the entry name of its document
     */
    private function packageDocument(EpubWorkingCopy $copy, ?EpubPackage $package): array
    {
        if ($package === null) {
            throw new EditorException('The package document does not parse: fix it in its tab first.');
        }
        $name = $copy->resolve($package->opfPath) ?? throw new EditorNotFoundException(sprintf('The book has no file "%s".', $package->opfPath));

        return [$package, $name];
    }

    private function model(EpubWorkingCopy $copy, EpubPackage $package, string $name): array
    {
        $file = EpubXmlFile::load($copy, $name);
        $metadata = $this->metadataElement($file);
        $algorithms = $this->obfuscationAlgorithms($copy);
        $idpf = in_array(EpubEncryption::IDPF_FONT_OBFUSCATION, $algorithms, true);
        $adobe = in_array(EpubEncryption::ADOBE_FONT_OBFUSCATION, $algorithms, true);

        $identifiers = $this->dc($file, $metadata, 'identifier');
        $unique = $this->uniqueIdentifier($package, $identifiers);
        $adobeKey = $adobe ? $this->adobeKeyIdentifier($identifiers) : null;
        $title = $this->mainTitle($file, $metadata);
        $date = $this->publicationDate($file, $metadata);
        $modified = $this->modifiedMeta($file, $metadata);
        $series = $this->series($file, $metadata);

        return [
            'etag' => $copy->currentSha1($name),
            'opf_path' => $name,
            'version' => $package->version,
            'epub3' => $package->isEpub3(),
            'title' => $title === null ? null : self::value($title),
            'creators' => $this->people($file, $metadata, 'creator'),
            'contributors' => $this->people($file, $metadata, 'contributor'),
            'languages' => $this->values($file, $metadata, 'language'),
            'publisher' => self::valueOrNull($this->dc($file, $metadata, 'publisher')[0] ?? null),
            'date' => self::valueOrNull($date),
            'description' => self::valueOrNull($this->dc($file, $metadata, 'description')[0] ?? null),
            'subjects' => $this->values($file, $metadata, 'subject'),
            'identifiers' => array_map(static fn (\DOMElement $element, int $index): array => [
                'index' => $index,
                'value' => self::value($element),
                'scheme' => self::clean($element->getAttributeNS(EpubXmlFile::NS_OPF, 'scheme')),
                'id' => self::clean($element->getAttribute('id')),
                'unique' => $element === $unique,
                'locked' => ($idpf && $element === $unique) || $element === $adobeKey,
            ], $identifiers, array_keys($identifiers)),
            'rights' => self::valueOrNull($this->dc($file, $metadata, 'rights')[0] ?? null),
            'series' => $series['name'],
            'series_index' => $series['index'],
            'modified' => self::valueOrNull($modified),
            'font_obfuscation' => ['idpf' => $idpf, 'adobe' => $adobe],
        ];
    }

    // Reading

    private function metadataElement(EpubXmlFile $file): \DOMElement
    {
        // Some EPUB 2 files put the package elements in no namespace: by local name, as EpubPackageReader
        $metadata = $file->xpath->query('/*[local-name()="package"]/*[local-name()="metadata"]')->item(0);
        if (!$metadata instanceof \DOMElement) {
            throw new EditorException(sprintf('"%s" has no <metadata> element.', $file->name));
        }

        return $metadata;
    }

    /**
     * The Dublin Core elements of a name, in document order (also inside the <dc-metadata> of OPF 1 files).
     *
     * @return list<\DOMElement>
     */
    private function dc(EpubXmlFile $file, \DOMElement $metadata, string $name): array
    {
        return array_values(iterator_to_array($file->xpath->query('.//dc:' . $name, $metadata)));
    }

    /**
     * @return list<\DOMElement>
     */
    private function metas(EpubXmlFile $file, \DOMElement $metadata): array
    {
        return array_values(iterator_to_array($file->xpath->query('.//*[local-name()="meta"]', $metadata)));
    }

    /**
     * The metas that refine an element (refines="#its id"), of one property or all, in document order.
     *
     * @return list<\DOMElement>
     */
    private function refinesOf(EpubXmlFile $file, \DOMElement $metadata, \DOMElement $element, ?string $property = null): array
    {
        $id = $element->getAttribute('id');
        if ($id === '') {
            return [];
        }

        return array_values(array_filter(
            $this->metas($file, $metadata),
            static fn (\DOMElement $meta): bool => $meta !== $element
                && ltrim(trim($meta->getAttribute('refines')), '#') === $id
                && ($property === null || trim($meta->getAttribute('property')) === $property),
        ));
    }

    private function refinement(EpubXmlFile $file, \DOMElement $metadata, \DOMElement $element, string $property): ?string
    {
        return self::valueOrNull($this->refinesOf($file, $metadata, $element, $property)[0] ?? null);
    }

    /**
     * The role or the file-as of a person: its opf: attribute (also in EPUB 3 files, which still use it), else its
     * refinement, as EpubMetadataExtractor reads them.
     */
    private function personValue(EpubXmlFile $file, \DOMElement $metadata, \DOMElement $element, string $attribute): ?string
    {
        return self::clean($element->getAttributeNS(EpubXmlFile::NS_OPF, $attribute)) ?? $this->refinement($file, $metadata, $element, $attribute);
    }

    /**
     * The creators or the contributors, in the order the library shows them: by display-seq, then in document order.
     *
     * @return list<array{index: int, name: string, role: ?string, file_as: ?string}>
     */
    private function people(EpubXmlFile $file, \DOMElement $metadata, string $name): array
    {
        $people = [];
        foreach ($this->dc($file, $metadata, $name) as $index => $element) {
            $people[] = [
                'index' => $index,
                'name' => self::value($element),
                'role' => $this->personValue($file, $metadata, $element, 'role'),
                'file_as' => $this->personValue($file, $metadata, $element, 'file-as'),
                'sequence' => $this->sequence($file, $metadata, $element),
            ];
        }
        usort($people, static fn (array $a, array $b): int => [$a['sequence'], $a['index']] <=> [$b['sequence'], $b['index']]);

        return array_map(static function (array $person): array {
            unset($person['sequence']);

            return $person;
        }, $people);
    }

    private function sequence(EpubXmlFile $file, \DOMElement $metadata, \DOMElement $element): int
    {
        $sequence = $this->refinement($file, $metadata, $element, 'display-seq');

        return is_numeric($sequence) ? (int) $sequence : PHP_INT_MAX;
    }

    /**
     * @return list<array{index: int, value: string}>
     */
    private function values(EpubXmlFile $file, \DOMElement $metadata, string $name): array
    {
        return array_map(
            static fn (\DOMElement $element, int $index): array => ['index' => $index, 'value' => self::value($element)],
            $this->dc($file, $metadata, $name),
            array_keys($this->dc($file, $metadata, $name)),
        );
    }

    /**
     * The title refined as title-type "main", else the first one.
     */
    private function mainTitle(EpubXmlFile $file, \DOMElement $metadata): ?\DOMElement
    {
        $titles = $this->dc($file, $metadata, 'title');
        foreach ($titles as $title) {
            if (strtolower($this->refinement($file, $metadata, $title, 'title-type') ?? '') === 'main') {
                return $title;
            }
        }

        return $titles[0] ?? null;
    }

    /**
     * The dc:date with opf:event "publication", else the first one without an event (EPUB 2 files often carry a
     * "modification" date only).
     */
    private function publicationDate(EpubXmlFile $file, \DOMElement $metadata): ?\DOMElement
    {
        $withoutEvent = null;
        foreach ($this->dc($file, $metadata, 'date') as $date) {
            $event = strtolower(trim($date->getAttributeNS(EpubXmlFile::NS_OPF, 'event')));
            if ($event === 'publication') {
                return $date;
            }
            if ($event === '') {
                $withoutEvent ??= $date;
            }
        }

        return $withoutEvent;
    }

    private function modifiedMeta(EpubXmlFile $file, \DOMElement $metadata): ?\DOMElement
    {
        foreach ($this->metas($file, $metadata) as $meta) {
            if (trim($meta->getAttribute('property')) === 'dcterms:modified' && trim($meta->getAttribute('refines')) === '') {
                return $meta;
            }
        }

        return null;
    }

    /**
     * The series as the library reads it: a belongs-to-collection of type "series" (or without a type), else
     * calibre:series; the metas that hold it.
     *
     * @return array{name: ?string, index: ?string, collection: ?\DOMElement, calibre: ?\DOMElement, calibre_index: ?\DOMElement}
     */
    private function series(EpubXmlFile $file, \DOMElement $metadata): array
    {
        $collection = null;
        $calibre = null;
        $calibreIndex = null;
        foreach ($this->metas($file, $metadata) as $meta) {
            if ($collection === null && trim($meta->getAttribute('property')) === 'belongs-to-collection'
                && trim($meta->getAttribute('refines')) === '' && self::value($meta) !== ''
                && strtolower($this->refinement($file, $metadata, $meta, 'collection-type') ?? 'series') === 'series') {
                $collection = $meta;
            }
            if ($meta->getAttribute('name') === 'calibre:series') {
                $calibre ??= $meta;
            } elseif ($meta->getAttribute('name') === 'calibre:series_index') {
                $calibreIndex ??= $meta;
            }
        }
        if ($collection !== null) {
            $name = self::value($collection);
            $index = $this->refinement($file, $metadata, $collection, 'group-position');
        } else {
            $name = self::clean($calibre?->getAttribute('content'));
            $index = $name === null ? null : self::clean($calibreIndex?->getAttribute('content'));
        }

        return ['name' => $name, 'index' => $index, 'collection' => $collection, 'calibre' => $calibre, 'calibre_index' => $calibreIndex];
    }

    /**
     * The identifier the package names as unique-identifier; else the first one, as the font obfuscation and the
     * library take it.
     *
     * @param list<\DOMElement> $identifiers
     */
    private function uniqueIdentifier(EpubPackage $package, array $identifiers): ?\DOMElement
    {
        if ($package->uniqueIdentifierId !== '') {
            foreach ($identifiers as $identifier) {
                if ($identifier->getAttribute('id') === $package->uniqueIdentifierId) {
                    return $identifier;
                }
            }
        }

        return $identifiers[0] ?? null;
    }

    /**
     * The value of the unique identifier, which the NCX repeats as its dtb:uid.
     */
    private function uniqueValue(EpubPackage $package, EpubXmlFile $file, \DOMElement $metadata): ?string
    {
        $identifier = $this->uniqueIdentifier($package, $this->dc($file, $metadata, 'identifier'));

        return $identifier === null ? null : self::value($identifier);
    }

    /**
     * The identifier the Adobe font obfuscation takes its key from: the first one that ends with a UUID
     * (EpubFontObfuscation::adobeKey()).
     *
     * @param list<\DOMElement> $identifiers
     */
    private function adobeKeyIdentifier(array $identifiers): ?\DOMElement
    {
        foreach ($identifiers as $identifier) {
            $parts = explode(':', trim($identifier->textContent));
            if (preg_match(self::UUID_PATTERN, strtolower((string) end($parts)))) {
                return $identifier;
            }
        }

        return null;
    }

    /**
     * The font obfuscation algorithms the book uses (encryption.xml), none when it has no such file or it does not
     * parse (the preview and the readers could not de-obfuscate the fonts then either).
     *
     * @return list<string>
     */
    private function obfuscationAlgorithms(EpubWorkingCopy $copy): array
    {
        try {
            $encryption = EpubEncryption::read($copy);
        } catch (EpubReadException) {
            return [];
        }
        $algorithms = [];
        foreach ($copy->getEntries() as $entry) {
            $algorithm = $encryption->getObfuscation($entry['name']);
            if ($algorithm !== null) {
                $algorithms[$algorithm] = true;
            }
        }

        return array_keys($algorithms);
    }

    /**
     * The keys of the obfuscated fonts, computed on the document as it is now: what must not change.
     *
     * @param list<string> $algorithms
     *
     * @return array{idpf: ?string, adobe: ?string}
     */
    private function fontKeys(EpubPackage $package, EpubXmlFile $file, array $algorithms): array
    {
        $current = new EpubPackage($package->opfPath, $package->version, $package->uniqueIdentifierId, $file->document, $file->xpath, null, [], []);

        return [
            'idpf' => in_array(EpubEncryption::IDPF_FONT_OBFUSCATION, $algorithms, true) ? EpubFontObfuscation::idpfKey($current) : null,
            'adobe' => in_array(EpubEncryption::ADOBE_FONT_OBFUSCATION, $algorithms, true) ? EpubFontObfuscation::adobeKey($current) : null,
        ];
    }

    // Writing

    /**
     * The NCX with its dtb:uid set to the new unique identifier, which it repeats (EPUBCheck reports an NCX whose
     * dtb:uid differs from it); loaded and changed before anything is written, saved with the package document. Null
     * when the book has no NCX. Only a dtb:uid the NCX has is changed: none is added.
     *
     * @throws EditorException when the NCX cannot be loaded (not well-formed...): as for the table of contents, the
     *                         change is refused rather than written with an NCX left on the old identifier
     */
    private function ncxWithUid(EpubWorkingCopy $copy, EpubPackage $package, string $uid): ?EpubXmlFile
    {
        $name = EpubTocEditor::ncxName($copy, $package);
        if ($name === null) {
            return null;
        }
        try {
            $ncx = EpubXmlFile::load($copy, $name);
        } catch (EditorException $e) {
            throw new EditorException(sprintf('The NCX repeats the unique identifier, and it cannot be changed: %s', $e->getMessage()), 0, $e);
        }
        foreach ($ncx->xpath->query('/*[local-name()="ncx"]/*[local-name()="head"]/*[local-name()="meta"][@name="dtb:uid"]') as $meta) {
            if ($meta->getAttribute('content') !== $uid) {
                $meta->setAttribute('content', $uid);
            }
        }

        return $ncx;
    }

    private function writeTitle(EpubXmlFile $file, \DOMElement $metadata, string $text): void
    {
        if ($text === '') {
            throw new EditorException('The book needs a title.');
        }
        $title = $this->mainTitle($file, $metadata);
        if ($title === null) {
            $this->placeDc($file, $metadata, $this->newDc($metadata, 'title', $text), 'title');
        } elseif (self::value($title) !== $text) {
            EpubXmlNodes::setText($title, $text);
        }
    }

    /**
     * A single value (publisher, date, description, rights): the element is changed, created after the elements of
     * its kind, or removed (with its refinements) when the value is empty. $valid checks a value that changed.
     *
     * @param (callable(string): bool)|null $valid
     */
    private function writeSingle(EpubXmlFile $file, \DOMElement $metadata, string $name, ?\DOMElement $element, ?string $value, ?callable $valid = null, string $message = ''): void
    {
        if ($value === null) {
            if ($element !== null) {
                $this->removeElement($file, $metadata, $element);
            }

            return;
        }
        if ($element !== null && self::value($element) === $value) {
            return;
        }
        if ($valid !== null && !$valid($value)) {
            throw new EditorException(sprintf($message, $value));
        }
        if ($element !== null) {
            EpubXmlNodes::setText($element, $value);
        } else {
            $this->placeDc($file, $metadata, $this->newDc($metadata, $name, $value), $name);
        }
    }

    /**
     * @param list<array{index?: ?int, value: string}> $entries
     */
    private function writeValues(EpubXmlFile $file, \DOMElement $metadata, string $name, array $entries, ?string $pattern = null, string $message = ''): void
    {
        $this->reconcile(
            $file,
            $metadata,
            $name,
            $entries,
            static function (\DOMElement $element, array $entry) use ($pattern, $message): void {
                $value = EpubXmlNodes::trim((string) $entry['value']);
                if (self::value($element) === $value) {
                    return;
                }
                if ($pattern !== null && !preg_match($pattern, $value)) {
                    throw new EditorException(sprintf($message, $value));
                }
                EpubXmlNodes::setText($element, $value);
            },
        );
    }

    /**
     * Creators or contributors: the name, the role and the file-as of each, in the order sent.
     *
     * When the book orders them with display-seq refinements, the elements stay where they are and the numbers say
     * the new order (only when it changed); otherwise the elements are moved.
     *
     * @param list<array{index?: ?int, name: string, role?: ?string, file_as?: ?string}> $entries
     */
    private function writePeople(EpubXmlFile $file, \DOMElement $metadata, bool $epub3, string $name, array $entries): void
    {
        $sequenced = false;
        foreach ($this->dc($file, $metadata, $name) as $element) {
            $sequenced = $sequenced || $this->refinesOf($file, $metadata, $element, 'display-seq') !== [];
        }
        $elements = $this->reconcile(
            $file,
            $metadata,
            $name,
            $entries,
            function (\DOMElement $element, array $entry) use ($file, $metadata, $epub3, $name): void {
                $text = EpubXmlNodes::trim((string) $entry['name']);
                if (self::value($element) !== $text) {
                    EpubXmlNodes::setText($element, $text);
                }
                $this->writePersonValue($file, $metadata, $epub3, $element, 'role', self::clean($entry['role'] ?? null), $name);
                $this->writePersonValue($file, $metadata, $epub3, $element, 'file-as', self::clean($entry['file_as'] ?? null), $name);
            },
            keepOrder: $sequenced,
        );
        if (!$sequenced) {
            return;
        }
        // The order EpubMetadataExtractor will read: by display-seq, then in document order
        $positions = [];
        foreach ($this->dc($file, $metadata, $name) as $position => $element) {
            $positions[spl_object_id($element)] = $position;
        }
        $read = $elements;
        usort($read, fn (\DOMElement $a, \DOMElement $b): int => [$this->sequence($file, $metadata, $a), $positions[spl_object_id($a)]]
            <=> [$this->sequence($file, $metadata, $b), $positions[spl_object_id($b)]]);
        if ($read !== $elements) {
            foreach ($elements as $position => $element) {
                $this->setRefine($file, $metadata, $element, 'display-seq', (string) ($position + 1), null, $name);
            }
        }
    }

    /**
     * Writes a role or a file-as in each form the person already has (opf: attribute, refinement), so that a reader
     * of either finds the new value; a person with neither gets the form of the EPUB version.
     */
    private function writePersonValue(EpubXmlFile $file, \DOMElement $metadata, bool $epub3, \DOMElement $element, string $attribute, ?string $value, string $idBase): void
    {
        if ($this->personValue($file, $metadata, $element, $attribute) === $value) {
            return;
        }
        if ($attribute === 'role' && $value !== null && !preg_match(self::ROLE_PATTERN, $value)) {
            throw new EditorException(sprintf('"%s" is not a role: a MARC relator code (aut, ill, trl...).', $value));
        }
        $hasAttribute = $element->hasAttributeNS(EpubXmlFile::NS_OPF, $attribute);
        $hasRefinement = $this->refinesOf($file, $metadata, $element, $attribute) !== [];
        if ($hasAttribute || (!$epub3 && !$hasRefinement)) {
            $this->setOpfAttribute($metadata, $element, $attribute, $value);
        }
        if ($hasRefinement || ($epub3 && !$hasAttribute)) {
            $this->setRefine($file, $metadata, $element, $attribute, $value, $attribute === 'role' ? 'marc:relators' : null, $idBase);
        }
    }

    /**
     * @param list<array{index?: ?int, value: string, scheme?: ?string}> $entries
     */
    private function writeIdentifiers(EpubXmlFile $file, \DOMElement $metadata, EpubPackage $package, bool $epub3, array $entries): void
    {
        $existing = $this->dc($file, $metadata, 'identifier');
        $unique = $this->uniqueIdentifier($package, $existing);
        if ($unique !== null && !in_array(array_search($unique, $existing, true), array_map(static fn (array $entry): ?int => $entry['index'] ?? null, $entries), true)) {
            throw new EditorException(sprintf('The identifier "%s" is the unique identifier of the book (the package names it): it cannot be removed.', self::value($unique)));
        }
        $this->reconcile(
            $file,
            $metadata,
            'identifier',
            $entries,
            function (\DOMElement $element, array $entry) use ($metadata, $epub3): void {
                $value = EpubXmlNodes::trim((string) $entry['value']);
                if (self::value($element) !== $value) {
                    EpubXmlNodes::setText($element, $value);
                }
                // opf:scheme is EPUB 2: an EPUB 3 identifier keeps the one it has, and gets none
                $scheme = self::clean($entry['scheme'] ?? null);
                $hasScheme = $element->hasAttributeNS(EpubXmlFile::NS_OPF, 'scheme');
                if ($scheme !== self::clean($element->getAttributeNS(EpubXmlFile::NS_OPF, 'scheme')) && (!$epub3 || $hasScheme)) {
                    $this->setOpfAttribute($metadata, $element, 'scheme', $scheme);
                }
            },
        );
    }

    private function writeSeries(EpubXmlFile $file, \DOMElement $metadata, bool $epub3, ?string $name, ?string $index): void
    {
        $series = $this->series($file, $metadata);
        $index = $name === null ? null : $index;
        if ($name === $series['name'] && $index === $series['index']) {
            return;
        }
        if ($index !== null && $index !== $series['index'] && !preg_match(self::SERIES_INDEX_PATTERN, $index)) {
            throw new EditorException(sprintf('The volume "%s" is not a number from 0 to 9999 (1, 2.5...).', $index));
        }
        $collection = $series['collection'];
        $calibre = $series['calibre'];
        $calibreIndex = $series['calibre_index'];
        if ($name === null) {
            foreach ([$collection, $calibre, $calibreIndex] as $element) {
                if ($element !== null) {
                    $this->removeElement($file, $metadata, $element);
                }
            }

            return;
        }

        // Each form the book has is kept up to date: readers read one or the other
        if ($collection !== null) {
            if (self::value($collection) !== $name) {
                EpubXmlNodes::setText($collection, $name);
            }
            $this->setRefine($file, $metadata, $collection, 'group-position', $index, null, 'collection');
        }
        if ($calibre !== null) {
            if (EpubXmlNodes::trim($calibre->getAttribute('content')) !== $name) {
                $calibre->setAttribute('content', $name);
            }
            if ($index === null) {
                if ($calibreIndex !== null) {
                    $this->removeElement($file, $metadata, $calibreIndex);
                }
            } elseif ($calibreIndex !== null) {
                if (EpubXmlNodes::trim($calibreIndex->getAttribute('content')) !== $index) {
                    $calibreIndex->setAttribute('content', $index);
                }
            } else {
                EpubXmlNodes::insertAfter($this->namedMeta($metadata, 'calibre:series_index', $index), $calibre);
            }
        }
        if ($collection !== null || $calibre !== null) {
            return;
        }

        // A calibre:series_index without its calibre:series goes: readers take the first index they find, and would
        // give the new series that old volume
        foreach ($this->metas($file, $metadata) as $meta) {
            if ($meta->getAttribute('name') === 'calibre:series_index') {
                $this->removeElement($file, $metadata, $meta);
            }
        }

        // A new series: the EPUB 3 way in EPUB 3, Calibre's in EPUB 2 (which has no series of its own)
        if ($epub3) {
            $collection = EpubXmlNodes::element($metadata, 'meta', $name);
            $collection->setAttribute('property', 'belongs-to-collection');
            $collection->setAttribute('id', $this->newId($file, 'collection'));
            $this->append($metadata, $collection);
            $this->setRefine($file, $metadata, $collection, 'collection-type', 'series', null, 'collection');
            $this->setRefine($file, $metadata, $collection, 'group-position', $index, null, 'collection');
        } else {
            $calibre = $this->namedMeta($metadata, 'calibre:series', $name);
            $this->append($metadata, $calibre);
            if ($index !== null) {
                EpubXmlNodes::insertAfter($this->namedMeta($metadata, 'calibre:series_index', $index), $calibre);
            }
        }
    }

    /**
     * dcterms:modified, the time of the last change of an EPUB 3 publication, in the form the specification asks
     * for (UTC, to the second).
     */
    private function touchModified(EpubXmlFile $file, \DOMElement $metadata): void
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        $modified = $this->modifiedMeta($file, $metadata);
        if ($modified === null) {
            $modified = EpubXmlNodes::element($metadata, 'meta', $now);
            $modified->setAttribute('property', 'dcterms:modified');
            $this->append($metadata, $modified);
        } elseif (self::value($modified) !== $now) {
            EpubXmlNodes::setText($modified, $now);
        }
    }

    /**
     * The elements of a list, matched with the entries sent back by their index: the elements not sent back are
     * removed, the others changed by $update, the new entries created after the entry before them (then $update
     * fills them). Without $keepOrder the elements are moved into the order of the entries, each with the metas
     * that refine it right after it.
     *
     * @param list<array<string, mixed>>               $entries
     * @param callable(\DOMElement, array): void $update
     *
     * @return list<\DOMElement> the elements, in the order of the entries
     */
    private function reconcile(EpubXmlFile $file, \DOMElement $metadata, string $name, array $entries, callable $update, bool $keepOrder = false): array
    {
        $existing = $this->dc($file, $metadata, $name);
        $kept = [];
        $wanted = [];
        foreach ($entries as $entry) {
            $index = $entry['index'] ?? null;
            if ($index === null) {
                continue;
            }
            if (!isset($existing[$index]) || isset($kept[$index])) {
                throw new EditorException(sprintf('The dc:%s entries sent do not match the package document: read the metadata again.', $name));
            }
            $kept[$index] = true;
            $wanted[] = $existing[$index];
        }
        $slots = [];
        foreach ($existing as $index => $element) {
            if (isset($kept[$index])) {
                $slots[] = $element;
            } else {
                $this->removeElement($file, $metadata, $element);
            }
        }
        if (!$keepOrder && $wanted !== $slots) {
            $this->reorder($file, $metadata, $slots, $wanted);
        }

        $elements = [];
        $previous = null;
        foreach ($entries as $entry) {
            $index = $entry['index'] ?? null;
            if ($index !== null) {
                $element = $existing[$index];
            } else {
                $element = $this->newDc($metadata, $name, '');
                if ($previous !== null) {
                    EpubXmlNodes::insertAfter($element, $this->blockEnd($file, $metadata, $previous));
                } elseif ($wanted !== []) {
                    EpubXmlNodes::insertBefore($element, $wanted[0]);
                } else {
                    $this->placeDc($file, $metadata, $element, $name);
                }
            }
            $update($element, $entry);
            $previous = $element;
            $elements[] = $element;
        }

        return $elements;
    }

    /**
     * Puts the elements of $slots in the order of $wanted (the same elements): each one takes the place of another,
     * with the metas right after it that refine it, and the white space between them stays where it was.
     *
     * The nodes are moved straight to their new place: through a document fragment, libxml would give each moved meta
     * a namespace declaration of its own ("<default:meta xmlns:default=...>").
     *
     * @param list<\DOMElement> $slots  in document order
     * @param list<\DOMElement> $wanted in the new order
     */
    private function reorder(EpubXmlFile $file, \DOMElement $metadata, array $slots, array $wanted): void
    {
        $blocks = [];
        $placeholders = [];
        foreach ($slots as $position => $element) {
            $nodes = [$element];
            $end = $this->blockEnd($file, $metadata, $element);
            for ($node = $element; $node !== $end && $node->nextSibling !== null;) {
                $node = $node->nextSibling;
                $nodes[] = $node;
            }
            $blocks[spl_object_id($element)] = $nodes;
            // A comment, not an empty text node: libxml would merge a text node into the white space before it
            $placeholders[$position] = $metadata->ownerDocument->createComment('');
            $element->parentNode->insertBefore($placeholders[$position], $element);
        }
        foreach ($wanted as $position => $element) {
            foreach ($blocks[spl_object_id($element)] as $node) {
                $placeholders[$position]->parentNode->insertBefore($node, $placeholders[$position]);
            }
        }
        foreach ($placeholders as $placeholder) {
            $placeholder->parentNode->removeChild($placeholder);
        }
    }

    /**
     * The last node of an element's block: the element, or the last of the metas right after it that refine it.
     */
    private function blockEnd(EpubXmlFile $file, \DOMElement $metadata, \DOMElement $element): \DOMNode
    {
        $id = $element->getAttribute('id');
        $end = $element;
        if ($id === '') {
            return $end;
        }
        for ($node = $element->nextSibling; $node !== null; $node = $node->nextSibling) {
            if ($node instanceof \DOMText && trim($node->data) === '') {
                continue;
            }
            if (!$node instanceof \DOMElement || $node->localName !== 'meta' || ltrim(trim($node->getAttribute('refines')), '#') !== $id) {
                break;
            }
            $end = $node;
        }

        return $end;
    }

    /**
     * Sets a refinement of an element (the first <meta refines="#id" property="...">), or removes every refinement of
     * that property when $value is null. A new refinement goes right after the element and its other refinements;
     * the element gets an id when it has none.
     */
    private function setRefine(EpubXmlFile $file, \DOMElement $metadata, \DOMElement $element, string $property, ?string $value, ?string $scheme, string $idBase): void
    {
        $refines = $this->refinesOf($file, $metadata, $element, $property);
        if ($value === null) {
            foreach ($refines as $meta) {
                $this->removeElement($file, $metadata, $meta);
            }

            return;
        }
        if ($refines !== []) {
            if (self::value($refines[0]) !== $value) {
                EpubXmlNodes::setText($refines[0], $value);
            }

            return;
        }
        $id = $element->getAttribute('id');
        if ($id === '') {
            $id = $this->newId($file, $idBase);
            $element->setAttribute('id', $id);
        }
        $meta = EpubXmlNodes::element($metadata, 'meta', $value);
        $meta->setAttribute('refines', '#' . $id);
        $meta->setAttribute('property', $property);
        if ($scheme !== null) {
            $meta->setAttribute('scheme', $scheme);
        }
        EpubXmlNodes::insertAfter($meta, $this->blockEnd($file, $metadata, $element));
    }

    /**
     * Sets or removes an opf: attribute (role, file-as, scheme). An attribute has no default namespace: in a file
     * that declares the OPF namespace only as the default one, the opf prefix is declared on the root element.
     *
     * Not with setAttributeNS() of an xmlns: attribute: on <metadata>, which is in that namespace, libxml would
     * rename the element itself to <opf:metadata>; and an opf: attribute set without a declared prefix gets an
     * "xmlns:default" of its own. createAttributeNS() declares the prefix on the root and changes nothing else.
     */
    private function setOpfAttribute(\DOMElement $metadata, \DOMElement $element, string $attribute, ?string $value): void
    {
        if ($value === null) {
            if ($element->hasAttributeNS(EpubXmlFile::NS_OPF, $attribute)) {
                $element->removeAttributeNS(EpubXmlFile::NS_OPF, $attribute);
            }

            return;
        }
        // lookupPrefix() gives null when the default namespace of the same element is OPF too (<package xmlns="…opf"
        // xmlns:opf="…opf">, a common layout): the "opf" prefix is looked up by name first
        $prefix = $element->lookupNamespaceURI('opf') === EpubXmlFile::NS_OPF ? 'opf' : $element->lookupPrefix(EpubXmlFile::NS_OPF);
        if ($prefix !== null && $prefix !== '') {
            $element->setAttributeNS(EpubXmlFile::NS_OPF, $prefix . ':' . $attribute, $value);

            return;
        }
        $node = $metadata->ownerDocument->createAttributeNS(EpubXmlFile::NS_OPF, 'opf:' . $attribute);
        $node->value = $value;
        $element->setAttributeNodeNS($node);
    }

    /**
     * Removes an element with the metas that refine it (and theirs).
     *
     * @param array<int, true> $removed the elements already being removed (a refinement chain that loops)
     */
    private function removeElement(EpubXmlFile $file, \DOMElement $metadata, \DOMElement $element, array $removed = []): void
    {
        $removed[spl_object_id($element)] = true;
        foreach ($this->refinesOf($file, $metadata, $element) as $meta) {
            if (!isset($removed[spl_object_id($meta)])) {
                $this->removeElement($file, $metadata, $meta, $removed);
            }
        }
        EpubXmlNodes::remove($element);
    }

    private function newDc(\DOMElement $metadata, string $name, string $text): \DOMElement
    {
        $prefix = $metadata->lookupPrefix(EpubXmlFile::NS_DC);
        $element = $metadata->ownerDocument->createElementNS(EpubXmlFile::NS_DC, ($prefix === null || $prefix === '' ? 'dc' : $prefix) . ':' . $name);
        if ($text !== '') {
            $element->appendChild($metadata->ownerDocument->createTextNode($text));
        }

        return $element;
    }

    private function namedMeta(\DOMElement $metadata, string $name, string $content): \DOMElement
    {
        $meta = EpubXmlNodes::element($metadata, 'meta');
        $meta->setAttribute('name', $name);
        $meta->setAttribute('content', $content);

        return $meta;
    }

    /**
     * Puts a new Dublin Core element after the last one of its name, else after the last Dublin Core element (they
     * usually come first), else at the end of the metadata.
     */
    private function placeDc(EpubXmlFile $file, \DOMElement $metadata, \DOMElement $element, string $name): void
    {
        $anchors = $this->dc($file, $metadata, $name) ?: iterator_to_array($file->xpath->query('.//dc:*', $metadata));
        $anchor = end($anchors);
        if ($anchor instanceof \DOMElement) {
            EpubXmlNodes::insertAfter($element, $this->blockEnd($file, $metadata, $anchor));
        } else {
            $this->append($metadata, $element);
        }
    }

    /**
     * Adds an element at the end of the metadata, indented like the last one.
     */
    private function append(\DOMElement $metadata, \DOMElement $element): void
    {
        $children = EpubXmlNodes::childElements($metadata);
        $last = end($children);
        if ($last instanceof \DOMElement) {
            EpubXmlNodes::insertAfter($element, $last);
        } else {
            $metadata->appendChild($element);
        }
    }

    /**
     * An id that no element of the package document has yet ("creator1", "collection2"...).
     */
    private function newId(EpubXmlFile $file, string $base): string
    {
        $ids = [];
        foreach ($file->xpath->query('//@id') as $attribute) {
            $ids[$attribute->nodeValue] = true;
        }
        for ($number = 1; isset($ids[$base . $number]); ++$number) {
        }

        return $base . $number;
    }

    /**
     * Whether a value is a W3CDTF date that exists: the pattern alone takes "2021-02-30" or "25:61", which the library
     * cannot read (EpubMetadataExtractor::parseDay()) and so loses. A year from 1 (checkdate()), hours 0-23, minutes and
     * seconds 0-59, a time zone offset within ±14:00. MetadataDrawer.jsx checks the same.
     */
    public static function isDate(string $value): bool
    {
        if (!preg_match(self::DATE_PATTERN, $value, $match, PREG_UNMATCHED_AS_NULL)) {
            return false;
        }
        [, $year, $month, $day, $hours, $minutes, $seconds, $offsetHours, $offsetMinutes] = array_pad($match, 9, null);

        return checkdate((int) ($month ?? 1), (int) ($day ?? 1), (int) $year)
            && ($hours === null || ((int) $hours <= 23 && (int) $minutes <= 59 && (int) ($seconds ?? 0) <= 59))
            && ($offsetHours === null || ((int) $offsetMinutes <= 59 && (int) $offsetHours * 60 + (int) $offsetMinutes <= 14 * 60));
    }

    /**
     * The text of an element as the editor page shows and sends it back: trimmed as JavaScript trims it, so that a
     * value sent back unchanged compares equal (EpubXmlNodes::trim()).
     */
    private static function value(\DOMElement $element): string
    {
        return EpubXmlNodes::trim($element->textContent);
    }

    private static function valueOrNull(?\DOMElement $element): ?string
    {
        return $element === null ? null : self::clean($element->textContent);
    }

    private static function clean(?string $value): ?string
    {
        $value = EpubXmlNodes::trim((string) $value);

        return $value === '' ? null : $value;
    }
}
