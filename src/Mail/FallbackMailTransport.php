<?php

declare(strict_types=1);

namespace Capell\MailLog\Mail;

use Capell\MailLog\Actions\RecordMailFallbackAction;
use Capell\MailLog\Support\MailLogHeader;
use Override;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * Sends through the primary mailer and, when its transport throws, resends the same message through
 * the fallback mailer, telling the Mail Log which mailer delivered it. Laravel's own `failover`
 * driver does the same retry but reports nothing about which transport delivered. With no fallback
 * the primary's exception is rethrown untouched, so a failure is never swallowed.
 */
final readonly class FallbackMailTransport implements TransportInterface
{
    public function __construct(
        private TransportInterface $primary,
        private string $primaryName,
        private ?TransportInterface $fallback = null,
        private ?string $fallbackName = null,
    ) {}

    #[Override]
    public function __toString(): string
    {
        return 'capell-fallback(' . $this->primary . ' ' . ($this->fallback ?? 'none') . ')';
    }

    #[Override]
    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        try {
            return $this->primary->send(clone $message, $envelope);
        } catch (TransportExceptionInterface $exception) {
            if (! $this->fallback instanceof TransportInterface || $this->fallbackName === null) {
                throw $exception;
            }

            $uuid = MailLogHeader::read($message);

            RecordMailFallbackAction::run($uuid, $this->primaryName, $this->fallbackName, $exception, delivered: false);

            $sent = $this->fallback->send(clone $message, $envelope);

            RecordMailFallbackAction::run($uuid, $this->primaryName, $this->fallbackName, $exception, delivered: true);

            return $sent;
        }
    }
}
