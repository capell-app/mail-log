<?php

declare(strict_types=1);

namespace Capell\MailLog\Support\Breaker;

/** A held message that can be sent again, exactly as it would have gone. */
interface HeldOutboundMessagePayload
{
    public function deliver(): void;

    /**
     * Every address the message goes to, so keyed hashes of them can be stored beside the encrypted
     * payload and privacy erasure can find the message without decrypting it.
     *
     * @return list<string>
     */
    public function recipientAddresses(): array;
}
