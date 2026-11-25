<?php

declare(strict_types=1);

use Capell\MailLog\Enums\MailLogStatus;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Tests\Fixtures\MailLogTestMailable;
use Capell\MailLog\Tests\Fixtures\MailLogTestNotification;
use Capell\MailLog\Tests\Fixtures\ThrowingTransport;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\Exception\TransportException;

/**
 * A `resilient` mailer whose primary always refuses the send, backed by the array mailer or by nothing.
 */
function useResilientMailer(?string $fallback): void
{
    Mail::extend('mail-log-throwing', static fn (): ThrowingTransport => new ThrowingTransport('Postmark is down'));
    config()->set('mail.mailers.throwing', ['transport' => 'mail-log-throwing']);
    config()->set('mail.mailers.resilient', ['transport' => 'capell-fallback', 'primary' => 'throwing', 'fallback' => $fallback]);
    config()->set('mail.default', 'resilient');
}

it('delivers through the fallback mailer when the primary throws and records which mailer delivered it', function (): void {
    // Catches: a transport failure losing the email, or the log claiming the configured mailer delivered it.
    useResilientMailer('array');

    Notification::route('mail', 'person@example.com')->notify(new MailLogTestNotification('Your sign-in code'));

    $entry = MailLogEntry::query()->sole();

    expect($this->sentArrayMessages())->toHaveCount(1)
        ->and($entry->status)->toBe(MailLogStatus::Sent)
        ->and($entry->mailer)->toBe('resilient')
        ->and($entry->delivered_mailer)->toBe('array')
        ->and($entry->fallback_from)->toBe('throwing')
        ->and($entry->fallback_reason)->toContain('Postmark is down');
});

it('records the failure and delivers nothing when no fallback mailer is configured', function (): void {
    // Catches: a failed send disappearing silently because nothing was configured to catch it.
    useResilientMailer(null);

    try {
        Mail::to('person@example.com')->send(new MailLogTestMailable);
    } catch (TransportException $transportException) {
        report($transportException);
    }

    $entry = MailLogEntry::query()->sole();

    expect($entry->status)->toBe(MailLogStatus::Failed)
        ->and($entry->error)->toContain('Postmark is down')
        ->and($entry->delivered_mailer)->toBeNull()
        ->and($entry->fallback_from)->toBeNull();
});

it('records the configured mailer as the deliverer when it works', function (): void {
    // Catches: delivered mailer left empty on the normal path, hiding which mailer sent it.
    Notification::route('mail', 'person@example.com')->notify(new MailLogTestNotification);

    expect(MailLogEntry::query()->sole()->delivered_mailer)->toBe('array');
});
