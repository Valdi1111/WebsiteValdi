<?php

namespace App\AnimeBundle\Model\Library;

/**
 * Preview of a removed mark action (mark, unmark, redownload) with the fingerprint that execution checks.
 */
readonly class RemovedPlan
{
    public const string MARK = 'mark';
    public const string UNMARK = 'unmark';
    public const string REDOWNLOAD = 'redownload';
    public const array ACTIONS = [self::MARK, self::UNMARK, self::REDOWNLOAD];

    /**
     * @param list<RemovedPlanRow> $rows
     * @param list<LibraryFixIssue> $errors global errors
     */
    public function __construct(
        public string $action,
        public array  $rows,
        public array  $errors,
        public string $fingerprint,
    ) {
    }

    /**
     * @return list<RemovedPlanRow>
     */
    public function eligibleRows(): array
    {
        return array_values(array_filter($this->rows, static fn(RemovedPlanRow $row): bool => $row->isEligible()));
    }

    public function canApply(): bool
    {
        return $this->errors === [] && $this->eligibleRows() !== [];
    }

    public function toArray(): array
    {
        $eligible = count($this->eligibleRows());

        return [
            'action' => $this->action,
            'fingerprint' => $this->fingerprint,
            'can_apply' => $this->canApply(),
            'summary' => ['eligible' => $eligible, 'excluded' => count($this->rows) - $eligible],
            'errors' => LibraryFixIssue::listToArray($this->errors),
            'rows' => array_map(static fn(RemovedPlanRow $row): array => $row->toArray(), $this->rows),
        ];
    }
}
