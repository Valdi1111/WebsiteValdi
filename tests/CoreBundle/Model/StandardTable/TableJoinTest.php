<?php

namespace App\Tests\CoreBundle\Model\StandardTable;

use App\AnimeBundle\Entity\ListAnime;
use App\CoreBundle\Model\StandardTable\TableJoin;
use Doctrine\ORM\Query\Expr\Join;
use PHPUnit\Framework\TestCase;

/**
 * The keyword before a join condition: ON for a join on an entity class, WITH for an association join, unless one
 * is given (doctrine/orm#12192 deprecates WITH on a class join, and an association join accepts only WITH).
 */
class TableJoinTest extends TestCase
{
    public function testAClassJoinWithAConditionUsesOn(): void
    {
        $join = TableJoin::left(ListAnime::class, 'a', 'a.id = e.id AND a.tracker = e.tracker');

        $this->assertSame(Join::ON, $join->getConditionType());
        $this->assertSame(Join::LEFT_JOIN, $join->getType());
    }

    public function testAnAssociationJoinWithAConditionUsesWith(): void
    {
        $join = TableJoin::inner('e.trackers', 't', 't.isTrigger = true');

        $this->assertSame(Join::WITH, $join->getConditionType());
        $this->assertSame(Join::INNER_JOIN, $join->getType());
    }

    public function testAnExplicitKeywordIsKept(): void
    {
        $this->assertSame(Join::WITH, TableJoin::left(ListAnime::class, 'a', 'a.id = e.id', Join::WITH)->getConditionType());
    }

    public function testAJoinWithoutConditionHasNoKeyword(): void
    {
        $this->assertNull(TableJoin::left('e.attempts', 'a')->getConditionType());
        $this->assertNull(TableJoin::left(ListAnime::class, 'a')->getConditionType());
    }

    public function testTheConstructorAlsoPicksTheKeyword(): void
    {
        // A condition without a keyword used to reach Doctrine as "LEFT JOIN ... a  a.id = e.id", which does not parse
        $join = new TableJoin(join: ListAnime::class, alias: 'a', condition: 'a.id = e.id');

        $this->assertSame(Join::ON, $join->getConditionType());
    }
}
