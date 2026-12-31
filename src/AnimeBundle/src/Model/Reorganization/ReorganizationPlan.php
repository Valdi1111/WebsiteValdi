<?php

namespace App\AnimeBundle\Model\Reorganization;

/**
 * Preview of a season folder operation. Executing it recomputes the plan and runs it only if the fingerprint is
 * unchanged and there is no error: what was shown is exactly what runs.
 */
readonly class ReorganizationPlan
{
    /**
     * @param list<ReorganizationRow> $rows
     * @param list<ReorganizationIssue> $errors errors not tied to one download
     * @param list<ReorganizationIssue> $warnings warnings not tied to one download
     * @param array{folder: ?string, offset: ?int}|null $current current association values (null when it does not exist)
     */
    public function __construct(
        private ReorganizationRequest $request,
        private ?array                $current,
        private array                 $rows,
        private array                 $errors,
        private array                 $warnings,
        private string                $fingerprint,
        private ?PlexmatchPlan        $plexmatch = null,
        /** @var list<string> folders the operation creates, top-down */
        private array                 $foldersToCreate = [],
        /** @var list<ReorganizationUnownedFile> files without record of the current folder, chosen or not (edit only) */
        private array                 $unownedFiles = [],
    ) {
    }

    /**
     * @return list<ReorganizationUnownedFile> the files without record that move with the season
     */
    public function getSelectedUnownedFiles(): array
    {
        return array_values(array_filter($this->unownedFiles, static fn(ReorganizationUnownedFile $file) => $file->isSelected()));
    }

    /**
     * Folders that do not exist and that the operation creates, top-down ("/Show" before "/Show/Stagione 2")
     *
     * @return list<string>
     */
    public function getFoldersToCreate(): array
    {
        return $this->foldersToCreate;
    }

    /**
     * The series ".plexmatch" (null for deletions: they never touch it)
     */
    public function getPlexmatch(): ?PlexmatchPlan
    {
        return $this->plexmatch;
    }

    public function getRequest(): ReorganizationRequest
    {
        return $this->request;
    }

    /**
     * @return array{folder: ?string, offset: ?int}|null
     */
    public function getCurrent(): ?array
    {
        return $this->current;
    }

    /**
     * @return list<ReorganizationRow>
     */
    public function getRows(): array
    {
        return $this->rows;
    }

    /**
     * @return list<ReorganizationIssue>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * @return list<ReorganizationIssue>
     */
    public function getWarnings(): array
    {
        return $this->warnings;
    }

    public function getFingerprint(): string
    {
        return $this->fingerprint;
    }

    public function hasErrors(): bool
    {
        if ($this->errors !== []) {
            return true;
        }
        foreach ($this->rows as $row) {
            if ($row->getErrors() !== []) {
                return true;
            }
        }

        return array_any($this->unownedFiles, static fn(ReorganizationUnownedFile $file) => $file->getErrors() !== []);
    }

    /**
     * Every error, global, per download and per file without record, as one list of messages.
     *
     * @return list<string>
     */
    public function errorMessages(): array
    {
        $messages = array_map(static fn(ReorganizationIssue $issue) => $issue->getMessage(), $this->errors);
        foreach ($this->rows as $row) {
            foreach ($row->getErrors() as $issue) {
                $messages[] = sprintf('#%d: %s', $row->getDownload()->getId(), $issue->getMessage());
            }
        }
        foreach ($this->unownedFiles as $file) {
            foreach ($file->getErrors() as $issue) {
                $messages[] = sprintf('%s: %s', $file->getName(), $issue->getMessage());
            }
        }

        return $messages;
    }

    /**
     * @return array<string, int>
     */
    public function summary(): array
    {
        $summary = ['downloads' => count($this->rows), 'files' => 0, 'errors' => count($this->errors), 'warnings' => count($this->warnings)];
        foreach (ReorganizationAction::cases() as $action) {
            $summary[$action->value] = 0;
        }
        foreach ($this->rows as $row) {
            $summary[$row->getAction()->value]++;
            $summary['files'] += count(array_filter($row->getFiles(), static fn(ReorganizationFile $file) => $file->moves()));
            $summary['errors'] += count($row->getErrors());
            $summary['warnings'] += count($row->getWarnings());
        }
        $unowned = $this->getSelectedUnownedFiles();
        $summary['files'] += count(array_filter($unowned, static fn(ReorganizationUnownedFile $file) => $file->getFile()->moves()));
        $summary['unowned_files'] = count($unowned);
        foreach ($unowned as $file) {
            $summary['errors'] += count($file->getErrors());
            $summary['warnings'] += count($file->getWarnings());
        }

        return $summary;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'request' => $this->request->toArray(),
            'current' => $this->current,
            'fingerprint' => $this->fingerprint,
            'can_apply' => !$this->hasErrors(),
            'summary' => $this->summary(),
            'errors' => array_map(static fn(ReorganizationIssue $issue) => $issue->toArray(), $this->errors),
            'warnings' => array_map(static fn(ReorganizationIssue $issue) => $issue->toArray(), $this->warnings),
            'rows' => array_map(static fn(ReorganizationRow $row) => $row->toArray(), $this->rows),
            'plexmatch' => $this->plexmatch?->toArray(),
            'folders_to_create' => $this->foldersToCreate,
            'unowned_files' => array_map(static fn(ReorganizationUnownedFile $file) => $file->toArray(), $this->unownedFiles),
        ];
    }
}
