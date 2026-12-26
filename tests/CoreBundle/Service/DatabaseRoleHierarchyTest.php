<?php

namespace App\Tests\CoreBundle\Service;

use App\CoreBundle\Entity\Role;
use App\CoreBundle\Entity\RoleHierarchy;
use App\CoreBundle\Repository\RoleRepository;
use App\CoreBundle\Service\DatabaseRoleHierarchy;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * The role hierarchy of the database, followed in both directions.
 */
class DatabaseRoleHierarchyTest extends KernelTestCase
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

    /**
     * The security panel of the profiler builds the service at every request, also of a public page that checks no role.
     */
    public function testTheContainerBuildsItWithoutReadingTheDatabase(): void
    {
        $repository = $this->createMock(RoleRepository::class);
        $repository->expects($this->never())->method('findRolesWithChildren');
        static::getContainer()->set(RoleRepository::class, $repository);
        static::getContainer()->get('core.security_hierarchy.cache')->clear();

        self::assertInstanceOf(DatabaseRoleHierarchy::class, static::getContainer()->get(DatabaseRoleHierarchy::class));
    }
}
