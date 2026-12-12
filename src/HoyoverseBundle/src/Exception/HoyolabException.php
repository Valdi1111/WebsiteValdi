<?php

namespace App\HoyoverseBundle\Exception;

class HoyolabException extends \RuntimeException
{
    /**
     * Retcodes HoYoLAB answered, with an empty message, while a game was in maintenance for a version update (Genshin
     * Impact, Wednesday 06:00 UTC+8). genshin.py names 10307 an internal database error: the meaning is observed, not
     * documented. The request may succeed later, and the account is fine.
     */
    public const array MAINTENANCE_RETCODES = [10307];

    private ?int $hoyolabStatusCode = 200;
    private ?int $hoyolabRetcode = null;
    private ?string $hoyolabMessage = null;
    private ?array $hoyolabBody = null;

    public function __construct(string $message = "", int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }

    public function getHoyolabStatusCode(): ?int
    {
        return $this->hoyolabStatusCode;
    }

    public function setHoyolabStatusCode(?int $hoyolabStatusCode): static
    {
        $this->hoyolabStatusCode = $hoyolabStatusCode;
        return $this;
    }

    public function getHoyolabRetcode(): ?int
    {
        return $this->hoyolabRetcode;
    }

    /**
     * Whether HoYoLAB answered as it does during a game maintenance (MAINTENANCE_RETCODES).
     */
    public function isMaintenance(): bool
    {
        return \in_array($this->hoyolabRetcode, self::MAINTENANCE_RETCODES, true);
    }

    public function setHoyolabRetcode(?int $hoyolabRetcode): static
    {
        $this->hoyolabRetcode = $hoyolabRetcode;
        return $this;
    }

    public function getHoyolabMessage(): ?string
    {
        return $this->hoyolabMessage;
    }

    public function setHoyolabMessage(?string $hoyolabMessage): static
    {
        $this->hoyolabMessage = $hoyolabMessage;
        return $this;
    }

    public function getHoyolabBody(): ?array
    {
        return $this->hoyolabBody;
    }

    public function setHoyolabBody(?array $hoyolabBody): static
    {
        $this->hoyolabBody = $hoyolabBody;
        return $this;
    }
}