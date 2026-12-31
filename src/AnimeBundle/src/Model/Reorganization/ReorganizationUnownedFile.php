<?php

namespace App\AnimeBundle\Model\Reorganization;

/**
 * A video file without record in the folder of the season folder being edited, and where it goes when it is chosen.
 * Built by SeasonFolderUnownedFiles; SeasonFolderReorganizer::plan() says which ones are chosen.
 */
class ReorganizationUnownedFile
{
    private bool $selected = false;

    /** @var list<ReorganizationIssue> why it cannot move: they block the operation when it is chosen */
    private array $issues = [];

    /** @var list<ReorganizationIssue> */
    private array $warnings = [];

    /**
     * @param ?string $episode the number in its name, null when there is none
     * @param list<int|float> $targetNumbers
     * @param bool $own whether its number is one of the anime's: chosen unless the user says otherwise
     * @param ?ReorganizationIssue $obstacle why it cannot move whatever the rest of the plan does
     */
    public function __construct(
        private readonly ReorganizationFile   $file,
        private readonly ?string              $episode,
        private readonly ?string              $targetEpisode,
        private readonly array                $targetNumbers,
        private readonly bool                 $own,
        private readonly ?ReorganizationIssue $obstacle = null,
    ) {
    }

    public function getFile(): ReorganizationFile
    {
        return $this->file;
    }

    public function getName(): string
    {
        return $this->file->getSourceName();
    }

    public function getTargetEpisode(): ?string
    {
        return $this->targetEpisode;
    }

    /**
     * @return list<int|float>
     */
    public function getTargetNumbers(): array
    {
        return $this->targetNumbers;
    }

    public function isOwn(): bool
    {
        return $this->own;
    }

    public function getObstacle(): ?ReorganizationIssue
    {
        return $this->obstacle;
    }

    /**
     * Whether it can be chosen: the page sends the names as JSON, which cannot hold a name in another encoding.
     */
    public function isSelectable(): bool
    {
        return mb_check_encoding($this->getName(), 'UTF-8');
    }

    public function isSelected(): bool
    {
        return $this->selected;
    }

    public function setSelected(bool $selected): void
    {
        $this->selected = $selected && $this->isSelectable();
    }

    public function addIssue(ReorganizationIssue $issue): void
    {
        $this->issues[] = $issue;
    }

    public function addWarning(string $code, string $message): void
    {
        $this->warnings[] = new ReorganizationIssue($code, $message);
    }

    /**
     * @return list<ReorganizationIssue>
     */
    public function getErrors(): array
    {
        return $this->selected ? $this->issues : [];
    }

    /**
     * @return list<ReorganizationIssue> with the reason why it stays, when it was left out for a problem
     */
    public function getWarnings(): array
    {
        return $this->selected ? $this->warnings : $this->issues;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            ...$this->file->toArray(),
            'source_name' => mb_scrub($this->getName(), 'UTF-8'),
            'target_name' => mb_scrub($this->file->getTargetName(), 'UTF-8'),
            'episode' => $this->episode,
            'target_episode' => $this->targetEpisode,
            'selectable' => $this->isSelectable(),
            'selected' => $this->selected,
            'errors' => array_map(static fn(ReorganizationIssue $issue) => $issue->toArray(), $this->getErrors()),
            'warnings' => array_map(static fn(ReorganizationIssue $issue) => $issue->toArray(), $this->getWarnings()),
        ];
    }
}
