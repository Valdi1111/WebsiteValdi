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
    ) {
    }

    /**
     * The series ".plexmatch" (null for deletions: they never touch it)
     */
    /**
     * Folders that do not exist and that the operation creates, top-down ("/Show" before "/Show/Stagione 2")
     *
     * @return list<string>
     */
    public function getFoldersToCreate(): array
    {
        return $this->foldersToCreate;
    }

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

        return false;
    }

    /**
     * Every error, global and per download, as one list of messages.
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
        ];
    }
}
