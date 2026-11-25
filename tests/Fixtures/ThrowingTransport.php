<?php

declare(strict_types=1);

namespace Capell\MailLog\Tests\Fixtures;

use Override;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * Stands in for a provider that refuses the send, with the kind of message Postmark returns.
 */
final readonly class ThrowingTransport implements TransportInterface
{
    public function __construct(private string $message) {}

    #[Override]
    public function __toString(): string
    {
        return 'throwing';
    }

    #[Override]
    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        throw new TransportException($this->message);
    }
}
