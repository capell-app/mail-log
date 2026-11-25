<?php

declare(strict_types=1);

namespace Capell\MailLog\Data;

/**
 * The mail health summary for one day of the operations digest: totals for every source, the sources
 * with the most problems, and the alerts still open.
 */
final readonly class MailHealthDigestData
{
    /**
     * @param  list<array{source: string, channel: string, sent: int, failed: int, bounced: int, complained: int, fell_back: int, held: int, bounce_rate: float, complaint_rate: float, failure_rate: float}>  $sources  worst first, limited to the digest size
     * @param  list<array{source: string, metrics: list<string>}>  $openIncidents
     */
    public function __construct(
        public string $date,
        public int $sent,
        public int $failed,
        public int $bounced,
        public int $complained,
        public int $fellBack,
        public int $held,
        public array $sources,
        public array $openIncidents,
    ) {}

    /** A day with no mail and nothing open leaves the section out. */
    public function isEmpty(): bool
    {
        return $this->sent === 0 && $this->failed === 0 && $this->held === 0 && $this->openIncidents === [];
    }
}
