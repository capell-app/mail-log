<?php

declare(strict_types=1);

namespace Capell\MailLog\Support;

/**
 * The log rows handed to the mailer in this request or job that the mailer has not yet confirmed.
 *
 * Laravel fires no event when a transport throws, so a row still listed here when the job ends,
 * the request terminates or a transport exception is reported never reached the provider.
 */
final class InFlightMailRegistry
{
    /** @var array<string, true> */
    private array $uuids = [];

    public function add(string $uuid): void
    {
        $this->uuids[$uuid] = true;
    }

    public function remove(string $uuid): void
    {
        unset($this->uuids[$uuid]);
    }

    public function isEmpty(): bool
    {
        return $this->uuids === [];
    }

    /**
     * @return list<string>
     */
    public function pull(): array
    {
        $uuids = array_keys($this->uuids);
        $this->uuids = [];

        return $uuids;
    }
}
