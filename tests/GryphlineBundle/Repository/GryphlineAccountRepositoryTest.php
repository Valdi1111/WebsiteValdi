<?php

namespace App\Tests\GryphlineBundle\Repository;

use App\GryphlineBundle\Entity\GryphlineAccount;
use App\GryphlineBundle\Repository\GryphlineAccountRepository;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class GryphlineAccountRepositoryTest extends KernelTestCase
{
    use RepositoryDqlTrait;

    public function testTheFlagIsSavedOnlyWhenTheDatabaseHasTheOtherValue(): void
    {
        $repository = new GryphlineAccountRepository($this->recordingRegistry(GryphlineAccount::class));

        $this->assertFalse($repository->changeTokenRefreshFailed(new GryphlineAccount(), true), 'No row changed');

        $this->assertCount(1, $this->recordedDql);
        $compiled = $this->compileDql($this->recordedDql[0]);
        $this->assertSame('UPDATE gryphline_account SET token_refresh_failed = ? WHERE id = ? AND token_refresh_failed <> ?', $compiled['sql']);
        $this->assertSame([], $compiled['deprecations']);
    }
}
