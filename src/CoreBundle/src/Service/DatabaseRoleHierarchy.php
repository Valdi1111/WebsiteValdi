<?php

namespace App\CoreBundle\Service;

use App\CoreBundle\Entity\RoleHierarchy;
use App\CoreBundle\Repository\RoleRepository;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\Lazy;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Contracts\Cache\CacheInterface;

// Lazy: the constructor reads the database when the cache is empty, and the profiler builds this service at every request
#[Lazy]
#[AsDecorator('security.role_hierarchy', priority: 100)]
class DatabaseRoleHierarchy implements RoleHierarchyInterface
{
    /** @var array<string, list<string>> */
    protected array $map;

    public function __construct(
        private readonly RoleRepository $roleRepo,
        #[Target('core.security_hierarchy.cache')]
        CacheInterface                  $cache
    )
    {
        $this->map = $cache->get("roles", [$this, 'buildRoleMap']);
    }

    public function getReachableRoleNames(array $roles): array
    {
        $reachableRoles = $roles;
        foreach ($roles as $role) {
            if (!isset($this->map[$role])) {
                continue;
            }
            array_push($reachableRoles, ...$this->map[$role]);
        }
        return array_values(array_unique($reachableRoles));
    }

    /**
     * The given roles and every role that implies one of them.
     *
     * @param list<string> $roles
     * @return list<string>
     */
    public function getParentRoleNames(array $roles): array
    {
        $parents = array_keys(array_filter($this->map, static fn (array $children): bool => array_intersect($children, $roles) !== []));

        return array_values(array_unique([...$roles, ...$parents]));
    }

    public function buildRoleMap(): array
    {
        $hierarchy = [];
        $roles = $this->roleRepo->findRolesWithChildren();
        foreach ($roles as $role) {
            $hierarchy[$role->getName()] = $role->getChildRoles()
                ->map(fn(RoleHierarchy $h) => $h->getChildRole()->getName())
                ->toArray();
        }

        $map = [];
        foreach ($hierarchy as $main => $roles) {
            $map[$main] = $roles;
            $visited = [];
            $additionalRoles = $roles;
            while ($role = array_shift($additionalRoles)) {
                if (!isset($hierarchy[$role])) {
                    continue;
                }

                $visited[] = $role;
                foreach ($hierarchy[$role] as $roleToAdd) {
                    $map[$main][] = $roleToAdd;
                }

                foreach (array_diff($hierarchy[$role], $visited) as $additionalRole) {
                    $additionalRoles[] = $additionalRole;
                }
            }
            $map[$main] = array_unique($map[$main]);
        }
        return $map;
    }
}
