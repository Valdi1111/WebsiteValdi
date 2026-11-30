<?php

namespace App\KurogamesBundle\Model\Sdk;

/**
 * One game role of the launcher role list ("queryPlayerInfo"), one per server region.
 */
final readonly class PlayerInfo
{
    /**
     * @param string      $region    Region key of the response (America, Europe, Asia, HMT, SEA)
     * @param string      $roleId    Game UID
     * @param string|null $headPhoto Id of the profile picture
     */
    public function __construct(
        public string $region,
        public string $roleId,
        public ?string $roleName = null,
        public ?int $level = null,
        public ?string $headPhoto = null,
    ) {
    }
}
