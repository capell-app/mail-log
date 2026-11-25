<?php

declare(strict_types=1);

namespace Capell\MailLog\Listeners;

use Capell\MailLog\Actions\RecordOutgoingMailAction;
use Capell\MailLog\Actions\ResolveOutboundMessageSourceAction;
use Capell\MailLog\Contracts\RecipientSuppressionList;
use Capell\MailLog\Enums\MailLogStatus;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Support\InFlightMailRegistry;
use Capell\MailLog\Support\SecurityMessageSources;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Takes suppressed recipients (a spam complaint or hard bounce, or another package's list) off a
 * message before it is sent, and cancels a message with nobody left. A cancelled message is still
 * logged, as suppressed, so the admin sees why it never went. Sign-in and security mail ignores
 * complaint suppressions, so a complaint about newsletters never stops a password reset.
 *
 * Laravel fires this event with `until()`: returning false cancels the message, and any other
 * non-null value would stop later listeners, so an allowed message returns null. A failure here
 * lets the message through and is logged by exception class only: a broken list must not stop
 * mail.
 */
final class SkipSuppressedRecipientsListener
{
    public function __construct(
        private readonly RecipientSuppressionList $suppressions,
    ) {}

    public function handle(MessageSending $event): ?bool
    {
        try {
            return $this->filter($event) ? null : false;
        } catch (Throwable $throwable) {
            Log::warning('Mail log could not check the suppression list.', ['exception' => $throwable::class]);

            return null;
        }
    }

    /**
     * @return bool whether the message may still be sent
     */
    private function filter(MessageSending $event): bool
    {
        $message = $event->message;
        $source = ResolveOutboundMessageSourceAction::run($event->data);
        $includeComplaints = ! SecurityMessageSources::isSecurity($source->sourceClass);

        $kept = ['to' => [], 'cc' => [], 'bcc' => []];
        $total = 0;
        $dropped = 0;

        foreach (['to' => $message->getTo(), 'cc' => $message->getCc(), 'bcc' => $message->getBcc()] as $field => $addresses) {
            foreach ($addresses as $address) {
                $total++;

                if ($this->suppressions->isSuppressed($address->getAddress(), $includeComplaints)) {
                    $dropped++;

                    continue;
                }

                $kept[$field][] = $address;
            }
        }

        if ($dropped === 0) {
            return true;
        }

        if ($dropped < $total) {
            $this->replace($message, $kept);

            return true;
        }

        $entry = RecordOutgoingMailAction::run($message, $event->data, $source);

        if ($entry instanceof MailLogEntry) {
            resolve(InFlightMailRegistry::class)->remove($entry->uuid);
            $entry->forceFill([
                'status' => MailLogStatus::Suppressed,
                'error' => (string) __('capell-mail-log::package.errors.suppressed_recipient'),
            ])->save();
        }

        return false;
    }

    /**
     * @param  array{to: list<Address>, cc: list<Address>, bcc: list<Address>}  $kept
     */
    private function replace(Email $message, array $kept): void
    {
        $message->to(...$kept['to']);
        $message->cc(...$kept['cc']);
        $message->bcc(...$kept['bcc']);
    }
}
