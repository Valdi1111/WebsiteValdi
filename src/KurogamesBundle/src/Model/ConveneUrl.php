<?php

namespace App\KurogamesBundle\Model;

/**
 * Convene history URL written by the game in its log, e.g.
 * https://aki-gm-resources-oversea.aki-game.net/aki/gacha/index.html#/record?svr_id=...&player_id=...&lang=en
 * &gacha_id=...&gacha_type=...&svr_area=global&record_id=...&resources_id=...&platform=PC
 *
 * The record id is the only credential of the convene record API: it is never printed (__toString() masks it)
 * and must never reach a log or an exception message.
 */
final readonly class ConveneUrl implements \Stringable
{
    private const string HOST_PATTERN = '/^aki-gm-resources(-oversea)?\.aki-game\.(net|com)$/';
    private const string PATH = '/aki/gacha/index.html';
    private const string FRAGMENT_PATH = '/record';
    private const string RECORD_ID_MASK = '***';

    private function __construct(
        public string $host,
        public string $playerId,
        public string $serverId,
        #[\SensitiveParameter]
        public string $recordId,
        public string $resourcesId,
        public ?string $lang,
        public ?string $serverArea,
        public ?string $gachaId,
        public ?string $gachaType,
    ) {
    }

    /**
     * Parses a pasted history URL. Surrounding whitespace and a trailing comma are tolerated.
     *
     * @throws \InvalidArgumentException when the URL is not a convene history URL (the message never quotes it)
     */
    public static function fromString(#[\SensitiveParameter] string $url): self
    {
        $url = trim($url, " \t\n\r\0\x0B,\"'");
        $parts = '' === $url ? false : parse_url($url);
        if (!\is_array($parts)) {
            throw new \InvalidArgumentException('This is not a convene history URL.');
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        if ('https' !== strtolower((string) ($parts['scheme'] ?? '')) || 1 !== preg_match(self::HOST_PATTERN, $host) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            throw new \InvalidArgumentException('This is not a convene history URL: unexpected host.');
        }

        [$fragmentPath, $fragmentQuery] = array_pad(explode('?', (string) ($parts['fragment'] ?? ''), 2), 2, '');
        if (self::PATH !== ($parts['path'] ?? '') || self::FRAGMENT_PATH !== $fragmentPath) {
            throw new \InvalidArgumentException('This is not a convene history URL: unexpected page.');
        }

        parse_str($fragmentQuery, $query);

        return new self(
            $host,
            self::param($query, 'player_id', '/^\d{1,20}$/', true),
            self::param($query, 'svr_id', '/^[A-Za-z0-9]{1,64}$/', true),
            self::param($query, 'record_id', '/^[A-Za-z0-9_-]{1,128}$/', true),
            self::param($query, 'resources_id', '/^[A-Za-z0-9_-]{1,128}$/', true),
            self::param($query, 'lang', '/^[A-Za-z-]{1,16}$/'),
            self::param($query, 'svr_area', '/^[A-Za-z0-9_-]{1,32}$/'),
            self::param($query, 'gacha_id', '/^[A-Za-z0-9_-]{1,64}$/'),
            self::param($query, 'gacha_type', '/^[A-Za-z0-9_-]{1,32}$/'),
        );
    }

    /**
     * The URL with the record id masked: safe to log or to show.
     */
    public function __toString(): string
    {
        $query = array_filter([
            'svr_id' => $this->serverId,
            'player_id' => $this->playerId,
            'lang' => $this->lang,
            'gacha_id' => $this->gachaId,
            'gacha_type' => $this->gachaType,
            'svr_area' => $this->serverArea,
            'record_id' => self::RECORD_ID_MASK,
            'resources_id' => $this->resourcesId,
        ], static fn (?string $value): bool => null !== $value);

        return sprintf('https://%s%s#%s?%s', $this->host, self::PATH, self::FRAGMENT_PATH, http_build_query($query));
    }

    /**
     * Never dump the record id (var_dump, dump(), error handlers).
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['url' => (string) $this];
    }

    /**
     * @param array<array-key, mixed> $query
     *
     * @return ($required is true ? string : string|null)
     */
    private static function param(array $query, string $name, string $pattern, bool $required = false): ?string
    {
        $value = $query[$name] ?? null;
        if (null === $value || '' === $value) {
            if ($required) {
                throw new \InvalidArgumentException(sprintf('The convene history URL has no "%s" parameter.', $name));
            }

            return null;
        }

        if (!\is_string($value) || 1 !== preg_match($pattern, $value)) {
            throw new \InvalidArgumentException(sprintf('The convene history URL has an invalid "%s" parameter.', $name));
        }

        return $value;
    }
}
