<?php

declare(strict_types=1);

use Capell\MailLog\Enums\MailLogRecipientKind;
use Capell\MailLog\Enums\MailLogStatus;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\MailLogRecipient;
use Capell\MailLog\Settings\MailLogSettings;
use Capell\MailLog\Support\InFlightMailRegistry;
use Capell\MailLog\Support\MailLogHeader;
use Capell\MailLog\Tests\Fixtures\MailLogTestMailable;
use Capell\MailLog\Tests\Fixtures\MailLogTestNotification;
use Capell\MailLog\Tests\Fixtures\QueuedMailLogTestNotification;
use Capell\MailLog\Tests\Fixtures\ThrowingTransport;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Mailer\Exception\TransportException;

// The storage-failure scenarios drop mail-log tables before exercising real mail delivery.
uses(UsesIsolatedMigrationDatabase::class);

function useThrowingMailer(string $message): void
{
    Mail::extend('mail-log-throwing', static fn (): ThrowingTransport => new ThrowingTransport($message));
    config()->set('mail.mailers.throwing', ['transport' => 'mail-log-throwing']);
    config()->set('mail.default', 'throwing');
}

/**
 * Every stored column of both tables, as one string, to prove a value never reached the database.
 */
function mailLogTableDump(): string
{
    return json_encode([
        DB::table((new MailLogEntry)->getTable())->get()->all(),
        DB::table((new MailLogRecipient)->getTable())->get()->all(),
    ], JSON_THROW_ON_ERROR);
}

it('records a notification sent through the mailer with hashed recipients, its class, subject, mailer and a sent status', function (): void {
    // Catches: listeners not wired, or the notification class, subject or provider id not captured.
    Notification::route('mail', 'Person@Example.com')->notify(new MailLogTestNotification('Your sign-in code'));

    $entry = MailLogEntry::query()->sole();

    expect($entry->status)->toBe(MailLogStatus::Sent)
        ->and($entry->notification_class)->toBe(MailLogTestNotification::class)
        ->and($entry->subject)->toBe('Your sign-in code')
        ->and($entry->mailer)->toBe('array')
        ->and($entry->recipient_count)->toBe(1)
        ->and($entry->sent_at)->not->toBeNull()
        ->and($entry->provider_message_id)->not->toBeEmpty()
        ->and($entry->recipients->sole()->recipient_hash)->toBe(MailLogRecipient::hashAddress('person@example.com'))
        ->and($entry->recipients->sole()->kind)->toBe(MailLogRecipientKind::To);
});

it('never stores a readable address or any of the message body', function (): void {
    // Catches: a plaintext recipient or the body leaking into the log, which the privacy design forbids.
    Notification::route('mail', 'person@example.com')->notify(new MailLogTestNotification);

    expect(mailLogTableDump())
        ->not->toContain('person@example.com')
        ->not->toContain('4F7Q-SECRET-CODE');
});

it('records cc and bcc recipients of a mailable under their own kind with its mailable class', function (): void {
    // Catches: only the To list being hashed, which would hide copied recipients from privacy erasure.
    Mail::to('to@example.com')->cc('cc@example.com')->bcc('bcc@example.com')->send(new MailLogTestMailable);

    $entry = MailLogEntry::query()->sole();

    expect($entry->mailable_class)->toBe(MailLogTestMailable::class)
        ->and($entry->notification_class)->toBeNull()
        ->and($entry->sourceClass())->toBe(MailLogTestMailable::class)
        ->and($entry->recipient_count)->toBe(3)
        ->and($entry->recipients->mapWithKeys(static fn (MailLogRecipient $recipient): array => [$recipient->kind->value => $recipient->recipient_hash])->all())
        ->toBe([
            'to' => MailLogRecipient::hashAddress('to@example.com'),
            'cc' => MailLogRecipient::hashAddress('cc@example.com'),
            'bcc' => MailLogRecipient::hashAddress('bcc@example.com'),
        ]);
});

it('keeps the provider message id the transport returned', function (): void {
    // Catches: storing Laravel's own id instead of the transport's, which Postmark webhooks could never match.
    $sentMessageId = null;
    Event::listen(MessageSent::class, static function (MessageSent $event) use (&$sentMessageId): void {
        $sentMessageId = $event->sent->getMessageId();
    });

    Mail::to('to@example.com')->send(new MailLogTestMailable);

    expect(MailLogEntry::query()->sole()->provider_message_id)->toBe($sentMessageId)
        ->and(MailLogHeader::read($this->sentArrayMessages()->sole()->getOriginalMessage()))->toBe(MailLogEntry::query()->sole()->uuid);
});

it('records nothing while logging is switched off', function (): void {
    // Catches: the settings switch being ignored.
    $settings = resolve(MailLogSettings::class);
    $settings->enabled = false;
    $settings->save();

    Notification::route('mail', 'person@example.com')->notify(new MailLogTestNotification);

    expect(MailLogEntry::query()->count())->toBe(0);
});

it('still sends the mail when the log cannot be written', function (): void {
    // Catches: a logging failure (here a missing table) breaking the site's mail.
    Schema::drop((new MailLogRecipient)->getTable());
    Schema::drop((new MailLogEntry)->getTable());

    Notification::route('mail', 'person@example.com')->notify(new MailLogTestNotification);

    expect($this->sentArrayMessages())->toHaveCount(1);
});

it('leaves no entry behind when its recipients cannot be written', function (): void {
    // Catches: a half-written entry with a recipient count but no recipient rows, which a privacy request can never find.
    Schema::drop((new MailLogRecipient)->getTable());

    Notification::route('mail', 'person@example.com')->notify(new MailLogTestNotification);

    expect(MailLogEntry::query()->count())->toBe(0)
        ->and($this->sentArrayMessages())->toHaveCount(1);
});

it('marks a queued message failed with sanitised error text when its transport throws', function (): void {
    // Catches: failed sends staying invisible, or the error keeping the recipient address or a credential.
    useThrowingMailer('Unable to send to person@example.com: Authorization: Bearer abc123 refused by the server.');

    expect(fn () => Notification::route('mail', 'person@example.com')->notify(new QueuedMailLogTestNotification))
        ->toThrow(TransportException::class);

    $entry = MailLogEntry::query()->sole();

    expect($entry->status)->toBe(MailLogStatus::Failed)
        ->and($entry->failed_at)->not->toBeNull()
        ->and($entry->notification_class)->toBe(QueuedMailLogTestNotification::class)
        ->and($entry->error)->toContain('TransportException')
        ->and($entry->error)->toContain('refused by the server')
        ->and($entry->error)->not->toContain('person@example.com')
        ->and($entry->error)->not->toContain('abc123');
});

it('records a Postmark inactive-recipient refusal as suppressed', function (): void {
    // Catches: a suppressed address being reported as a transport fault.
    useThrowingMailer('You tried to send to recipient(s) that have been marked as inactive. Found inactive addresses: person@example.com. Code 406');

    expect(fn () => Notification::route('mail', 'person@example.com')->notify(new QueuedMailLogTestNotification))
        ->toThrow(TransportException::class);

    expect(MailLogEntry::query()->sole()->status)->toBe(MailLogStatus::Suppressed);
});

it('marks a message sent outside a job failed when its transport exception is reported', function (): void {
    // Catches: a synchronous send that throws leaving its row as sending forever.
    useThrowingMailer('Connection could not be established with host smtp.example.com');

    try {
        Mail::to('person@example.com')->send(new MailLogTestMailable);
    } catch (TransportException $transportException) {
        report($transportException);
    }

    $entry = MailLogEntry::query()->sole();

    expect($entry->status)->toBe(MailLogStatus::Failed)
        ->and($entry->error)->toContain('Connection could not be established');
});

it('fails an unconfirmed message without detail when the request ends after the error was handled elsewhere', function (): void {
    // Catches: a swallowed transport error (as the App's Postmark middleware does) leaving no failure on the row.
    useThrowingMailer('Connection refused');

    try {
        Mail::to('person@example.com')->send(new MailLogTestMailable);
    } catch (TransportException) {
        // Handled by the caller and never reported.
    }

    expect(MailLogEntry::query()->sole()->status)->toBe(MailLogStatus::Sending);

    app()->terminate();

    $entry = MailLogEntry::query()->sole();

    expect($entry->status)->toBe(MailLogStatus::Failed)
        ->and($entry->error)->toBe(__('capell-mail-log::package.errors.unconfirmed'))
        ->and(resolve(InFlightMailRegistry::class)->isEmpty())->toBeTrue();
});
