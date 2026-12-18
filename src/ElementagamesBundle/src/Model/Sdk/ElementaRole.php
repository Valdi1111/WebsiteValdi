<?php

namespace App\ElementagamesBundle\Model\Sdk;

/**
 * Game role of a passport account, from /api/v3/passport/role/query.
 */
final readonly class ElementaRole
{
    public function __construct(
        public string $appId,
        public string $roleUid,
        public ?string $roleName,
        public ?string $serverId,
        public ?string $serverName,
        public ?int $level,
        public ?string $avatarKey,
    ) {
    }

    /** Lengths of the profile columns the values are stored in (ElementagamesGameProfile) */
    private const int MAX_UID_LENGTH = 50;
    private const int MAX_NAME_LENGTH = 100;
    private const int MAX_SERVER_LENGTH = 50;

    /**
     * Values longer than their profile column are cut; a role whose UID would not fit is left out (cutting it would
     * change the identity of the profile).
     *
     * @param array<string, mixed> $entry one item of the answer "list"
     */
    public static function fromAnswer(array $entry): ?self
    {
        $string = static fn (mixed $value, ?int $max = null): ?string => is_scalar($value) && trim((string) $value) !== ''
            ? ($max === null ? trim((string) $value) : mb_substr(trim((string) $value), 0, $max))
            : null;

        $roleUid = $string($entry['roleUid'] ?? null);
        $appId = $string($entry['appId'] ?? null);
        if ($roleUid === null || $appId === null || mb_strlen($roleUid) > self::MAX_UID_LENGTH) {
            return null;
        }

        // Level and avatar live in a JSON string ({"level": 33, "avatarKey": "...", ...})
        $extParams = $entry['extParams'] ?? null;
        $ext = is_string($extParams) ? json_decode($extParams, true) : $extParams;
        $ext = is_array($ext) ? $ext : [];

        $level = $ext['level'] ?? null;

        return new self(
            appId: $appId,
            roleUid: $roleUid,
            roleName: $string($entry['roleName'] ?? null, self::MAX_NAME_LENGTH),
            serverId: $string($entry['serverId'] ?? null, self::MAX_SERVER_LENGTH),
            serverName: $string($entry['serverName'] ?? null, self::MAX_SERVER_LENGTH),
            level: is_numeric($level) ? (int) $level : null,
            avatarKey: $string($entry['avatarKey'] ?? null, self::MAX_NAME_LENGTH) ?? $string($ext['avatarKey'] ?? null, self::MAX_NAME_LENGTH),
        );
    }
}
