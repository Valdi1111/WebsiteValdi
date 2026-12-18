<?php

namespace App\ElementagamesBundle\Model\Sdk;

/**
 * Session returned by webLogin and fetchCurrentToken.
 */
final readonly class ElementaLoginResult
{
    public function __construct(
        #[\SensitiveParameter]
        public string $channelToken,
        #[\SensitiveParameter]
        public string $heiToken,
        public string $passportId,
        public ?string $sdkUid,
        public ?\DateTimeImmutable $expiresAt,
    ) {
    }

    /**
     * @param array<string, mixed> $data     decrypted answer
     * @param ElementaSession|null  $current session the call was made with: its tokens stand in for the ones the
     *                                       answer leaves out, and no passport id is required (session reads)
     */
    public static function fromAnswer(array $data, ?ElementaSession $current = null): ?self
    {
        $string = static fn (string $key): string => is_scalar($data[$key] ?? null) ? trim((string) $data[$key]) : '';

        $channelToken = $string('channelToken');
        $heiToken = $string('heiToken');
        $passportId = $string('passportId');
        if ($current !== null) {
            $channelToken = $channelToken !== '' ? $channelToken : $current->channelToken;
            $heiToken = $heiToken !== '' ? $heiToken : $current->heiToken;
        }
        if ($channelToken === '' || $heiToken === '' || ($passportId === '' && $current === null)) {
            return null;
        }

        $expireTime = $data['expireTime'] ?? null;
        $expiresAt = null;
        if (is_numeric($expireTime) && (int) $expireTime > 0) {
            // Milliseconds; "@timestamp" dates are UTC: convert to the app timezone, which DATETIME columns assume
            $expiresAt = (new \DateTimeImmutable('@' . intdiv((int) $expireTime, 1000)))
                ->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        }

        $sdkUid = $string('sdkUid');

        return new self($channelToken, $heiToken, $passportId, $sdkUid !== '' ? $sdkUid : null, $expiresAt);
    }
}
