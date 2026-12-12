<?php

namespace App\CoreBundle\Model\StandardTable;

use Doctrine\ORM\Query\Expr\Join;

class TableJoin
{
    public function __construct(
        private readonly string  $join,
        private readonly string  $alias,
        private readonly string  $type = Join::LEFT_JOIN,
        private readonly ?string $conditionType = null,
        private readonly ?string $condition = null,
        private readonly ?string $indexBy = null,
    )
    {
    }

    public static function left(
        string  $join,
        string  $alias,
        ?string $condition = null,
        ?string $conditionType = null,
        ?string $indexBy = null,
    ): self
    {
        return new self(
            join: $join,
            alias: $alias,
            type: Join::LEFT_JOIN,
            conditionType: $condition !== null ? $conditionType : null,
            condition: $condition,
            indexBy: $indexBy
        );
    }

    public static function inner(
        string  $join,
        string  $alias,
        ?string $condition = null,
        ?string $conditionType = null,
        ?string $indexBy = null,
    ): self
    {
        return new self(
            join: $join,
            alias: $alias,
            type: Join::INNER_JOIN,
            conditionType: $condition !== null ? $conditionType : null,
            condition: $condition,
            indexBy: $indexBy
        );
    }

    public function getJoin(): string
    {
        return $this->join;
    }

    public function getAlias(): string
    {
        return $this->alias;
    }

    public function getType(): string
    {
        return $this->type;
    }

    /**
     * The keyword before the condition: the one given, else ON for a join on an entity class and WITH for an
     * association join ("e.trackers"). Doctrine ORM 3.7 deprecates WITH on a class join (doctrine/orm#12192) and
     * accepts only WITH after an association. Null when the join has no condition.
     */
    public function getConditionType(): ?string
    {
        if ($this->conditionType !== null || $this->condition === null) {
            return $this->conditionType;
        }

        return str_contains($this->join, '.') ? Join::WITH : Join::ON;
    }

    public function getCondition(): ?string
    {
        return $this->condition;
    }

    public function getIndexBy(): ?string
    {
        return $this->indexBy;
    }
}
