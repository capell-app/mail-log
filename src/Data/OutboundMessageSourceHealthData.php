<?php

declare(strict_types=1);

namespace Capell\MailLog\Data;

/**
 * What one message source did in a period, counted from the Mail Log entries made in it. Bounces and
 * complaints are counted against the messages that were sent, failures against every attempt.
 */
final readonly class OutboundMessageSourceHealthData
{
    public function __construct(
        public string $sourceKey,
        public int $sent,
        public int $failed,
        public int $bounced,
        public int $complained,
        public int $fellBack,
        public int $held,
    ) {}

    public static function empty(string $sourceKey): self
    {
        return new self($sourceKey, 0, 0, 0, 0, 0, 0);
    }

    public function attempts(): int
    {
        return $this->sent + $this->failed;
    }

    public function bounceRate(): float
    {
        return $this->percentage($this->bounced, $this->sent);
    }

    public function complaintRate(): float
    {
        return $this->percentage($this->complained, $this->sent);
    }

    public function failureRate(): float
    {
        return $this->percentage($this->failed, $this->attempts());
    }

    private function percentage(int $part, int $whole): float
    {
        return $whole === 0 ? 0.0 : round($part / $whole * 100, 2);
    }
}
