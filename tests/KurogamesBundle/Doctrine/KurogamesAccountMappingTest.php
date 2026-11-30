<?php

namespace App\Tests\KurogamesBundle\Doctrine;

use App\KurogamesBundle\Entity\KurogamesAccount;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Boots the real kernel without a database connection (metadata only): a Kuro Games account is linked at most
 * once per user, which the login relies on when two first logins of the same account run together.
 */
class KurogamesAccountMappingTest extends KernelTestCase
{
    public function testAKuroAccountIsUniquePerUser(): void
    {
        self::bootKernel();
        $metadata = static::getContainer()->get('doctrine')->getManager()->getClassMetadata(KurogamesAccount::class);

        $this->assertSame(['columns' => ['user_id', 'account_uid']], $metadata->table['uniqueConstraints']['IDX_kurogames_account_user_uid']);
        $this->assertArrayNotHasKey('IDX_kurogames_account_user_uid', $metadata->table['indexes'] ?? []);
    }
}
