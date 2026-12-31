<?php

namespace App\AnimeBundle\Model\Reorganization;

/**
 * A blocking error or a warning of a season folder operation preview.
 */
readonly class ReorganizationIssue
{
    // Errors (block the whole operation)
    public const string ASSOCIATION_EXISTS = 'association_exists';
    public const string ASSOCIATION_MISSING = 'association_missing';
    public const string FOLDER_MISSING = 'folder_missing';
    public const string FOLDER_NOT_ALLOWED = 'folder_not_allowed';
    /** The library cannot be read (unmounted disk): no folder is created, nothing moves */
    public const string LIBRARY_UNREACHABLE = 'library_unreachable';
    /** Files would move between the series and the films library, which are not on one filesystem (or one cannot be read) */
    public const string CROSS_DEVICE = 'cross_device';
    /** A film in parts whose provider episodes are not all numbers: the parts cannot be numbered */
    public const string PART_NUMBER = 'part_number';
    /** Warning: the names of the parts differ by more than "part<N>", so Plex will not join them */
    public const string PARTS_DIFFER = 'parts_differ';
    /** Warning: a film with several downloads that is not marked as a film in parts */
    public const string PARTS_SUGGESTED = 'parts_suggested';
    public const string RUNNING = 'running';
    public const string NEGATIVE_EPISODE = 'negative_episode';
    public const string TARGET_EXISTS = 'target_exists';
    public const string TARGET_OWNED = 'target_owned';
    public const string DUPLICATE_TARGET = 'duplicate_target';
    public const string DUPLICATE_SOURCE = 'duplicate_source';
    public const string FOREIGN_PARTIAL = 'foreign_partial';
    public const string FRAGMENTS = 'fragments';
    /** A file without record that the web server cannot write, so link() refuses it */
    public const string NOT_WRITABLE = 'not_writable';

    // Warnings
    public const string SOURCE_MISSING = 'source_missing';
    public const string SHARED_FOLDER = 'shared_folder';
    /** Warning: episode numbers of the anime already used in the folder by another anime or a file without record */
    public const string EPISODE_OVERLAP = 'episode_overlap';
    /** Warning: folders that do not exist yet and that the operation creates */
    public const string FOLDER_CREATED = 'folder_created';
    /** Warning: the series folder itself is new (a typo, or another spelling of an existing series?) */
    public const string SERIES_FOLDER_CREATED = 'series_folder_created';
    /** Warning: a new folder differs only by case from an existing one */
    public const string FOLDER_CASE = 'folder_case';
    /** Warning: a deletion back to the temp folder leaves files without record in the folder */
    public const string UNOWNED_FILES_LEFT = 'unowned_files_left';
    public const string MISALIGNED = 'misaligned';
    public const string PLEXMATCH_DIFFERENT = 'plexmatch_different';
    public const string MISSING_MARKER = 'missing_marker';
    public const string FILE_NUMBER_MISMATCH = 'file_number_mismatch';
    public const string UNPARSED_EPISODE = 'unparsed_episode';

    public function __construct(
        private string $code,
        private string $message,
    ) {
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    /**
     * @return array{code: string, message: string}
     */
    public function toArray(): array
    {
        return ['code' => $this->code, 'message' => $this->message];
    }
}
