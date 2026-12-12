<?php

namespace App\AnimeBundle\Model\Library;

/**
 * Preview of a Relink: the downloads that would point to other files, with the fingerprint that execution checks.
 */
readonly class RelinkPlan
{
    /**
     * @param list<RelinkPlanRow> $rows
     * @param list<LibraryFixIssue> $errors global errors
     * @param list<LibraryFixIssue> $warnings global warnings
     */
    public function __construct(
        public array  $rows,
        public array  $errors,
        public array  $warnings,
        public string $fingerprint,
    ) {
    }

    public function canApply(): bool
    {
        if ($this->rows === [] || $this->errors !== []) {
            return false;
        }
        foreach ($this->rows as $row) {
            if ($row->errors !== []) {
                return false;
            }
        }

        return true;
    }

    public function toArray(): array
    {
        return [
            'fingerprint' => $this->fingerprint,
            'can_apply' => $this->canApply(),
            'summary' => [
                'rows' => count($this->rows),
                'become_completed' => count(array_filter($this->rows, static fn(RelinkPlanRow $row): bool => $row->becomesCompleted())),
                'pieces' => array_sum(array_map(static fn(RelinkPlanRow $row): int => count($row->pieces), $this->rows)),
                'manual' => count(array_filter($this->rows, static fn(RelinkPlanRow $row): bool => $row->download !== null && $row->offset === null)),
            ],
            'errors' => LibraryFixIssue::listToArray($this->errors),
            'warnings' => LibraryFixIssue::listToArray($this->warnings),
            'rows' => array_map(static fn(RelinkPlanRow $row): array => $row->toArray(), $this->rows),
        ];
    }
}
