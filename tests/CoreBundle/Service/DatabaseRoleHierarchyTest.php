<?php

namespace App\Tests\CoreBundle\Service;

use App\CoreBundle\Entity\Role;
use App\CoreBundle\Entity\RoleHierarchy;
use App\CoreBundle\Repository\RoleRepository;
use App\CoreBundle\Service\DatabaseRoleHierarchy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * The role hierarchy of the database, followed in both directions.
 */
class DatabaseRoleHierarchyTest extends TestCase
{
    public function testTheRolesARoleImpliesAndTheRolesThatImplyIt(): void
    {
        $user = (new Role())->setName('ROLE_USER');
        $admin = (new Role())->setName('ROLE_ADMIN')->addChildRole((new RoleHierarchy())->setChildRole($user));
        $superAdmin = (new Role())->setName('ROLE_SUPER_ADMIN')->addChildRole((new RoleHierarchy())->setChildRole($admin));
        $repository = $this->createStub(RoleRepository::class);
        $repository->method('findRolesWithChildren')->willReturn([$admin, $superAdmin]);

        $hierarchy = new DatabaseRoleHierarchy($repository, new ArrayAdapter());

        self::assertSame(['ROLE_SUPER_ADMIN', 'ROLE_ADMIN', 'ROLE_USER'], $hierarchy->getReachableRoleNames(['ROLE_SUPER_ADMIN']));
        self::assertSame(['ROLE_USER', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN'], $hierarchy->getParentRoleNames(['ROLE_USER']));
        self::assertSame(['ROLE_SUPER_ADMIN'], $hierarchy->getParentRoleNames(['ROLE_SUPER_ADMIN']));
        self::assertSame(['ROLE_OTHER'], $hierarchy->getParentRoleNames(['ROLE_OTHER']));
    }
}
