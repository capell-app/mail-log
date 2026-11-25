<?php

declare(strict_types=1);

use Capell\Core\Data\Privacy\PrivacySubject;
use Capell\Core\Enums\PrivacyErasureMode;
use Capell\Core\Support\Privacy\PrivacySubjectRegistry;
use Capell\MailLog\Enums\MailLogStatus;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\MailLogRecipient;
use Capell\MailLog\Support\Privacy\MailLogPrivacyContributor;
use Capell\MailLog\Tests\Fixtures\MailLogTestMailable;
use Capell\MailLog\Tests\Fixtures\MailLogTestNotification;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

it('is registered with Core as both a privacy exporter and eraser', function (): void {
    // Catches: the contributor not being tagged, so privacy requests silently skip the mail log.
    $exporters = collect(app()->tagged(PrivacySubjectRegistry::EXPORTER_TAG))->map(static fn (object $contributor): string => $contributor::class)->all();
    $erasers = collect(app()->tagged(PrivacySubjectRegistry::ERASER_TAG))->map(static fn (object $contributor): string => $contributor::class)->all();

    expect($exporters)->toContain(MailLogPrivacyContributor::class)
        ->and($erasers)->toContain(MailLogPrivacyContributor::class);
});

it('exports only the subject\'s own messages without hashes or internal identifiers', function (): void {
    // Catches: another person's mail in an export, or hashes and ids leaking into it.
    Notification::route('mail', 'Subject@Example.com')->notify(new MailLogTestNotification('For the subject'));
    Notification::route('mail', 'someone-else@example.com')->notify(new MailLogTestNotification('For someone else'));

    $section = (new MailLogPrivacyContributor)->export(PrivacySubject::forEmail('subject@example.com'));
    $json = json_encode($section->data, JSON_THROW_ON_ERROR);

    expect(array_keys($section->data))->toBe(['mail_log'])
        ->and(collect($section->data)->flatten(1)->map(static fn (mixed $message): array => collect(is_array($message) ? $message : [])->only(['subject', 'status', 'received_as'])->all())->all())->toBe([[
            'subject' => 'For the subject',
            'received_as' => ['to'],
            'status' => MailLogStatus::Sent->value,
        ]])
        ->and($json)->not->toContain((string) MailLogRecipient::hashAddress('subject@example.com'))
        ->and($json)->not->toContain('uuid')
        ->and($json)->not->toContain('provider_message_id');
});

it('finds a user\'s mail through the email address on their record', function (): void {
    // Catches: a model subject without an explicit address exporting nothing.
    $user = User::factory()->create(['email' => 'member@example.com']);
    Notification::route('mail', 'member@example.com')->notify(new MailLogTestNotification);

    $contributor = new MailLogPrivacyContributor;

    expect($contributor->supports(PrivacySubject::forModel($user)))->toBeTrue()
        ->and($contributor->export(PrivacySubject::forModel($user))->data['mail_log'])->toHaveCount(1);
});

it('erases a person: sole-recipient messages go, shared messages stay for the others', function (): void {
    // Catches: erasure leaving the person's hash behind, or deleting other recipients' records.
    Notification::route('mail', 'subject@example.com')->notify(new MailLogTestNotification('Only for the subject'));
    Mail::to('subject@example.com')->cc('colleague@example.com')->send(new MailLogTestMailable);

    $receipt = (new MailLogPrivacyContributor)->erase(PrivacySubject::forEmail('subject@example.com'), PrivacyErasureMode::Anonymize);

    $shared = MailLogEntry::query()->sole();

    expect($receipt->mode)->toBe(PrivacyErasureMode::Delete)
        ->and($receipt->affectedRecords)->toBe(2)
        ->and($shared->mailable_class)->toBe(MailLogTestMailable::class)
        ->and($shared->recipient_count)->toBe(1)
        ->and($shared->recipients->sole()->recipient_hash)->toBe(MailLogRecipient::hashAddress('colleague@example.com'))
        ->and(MailLogRecipient::query()->where('recipient_hash', MailLogRecipient::hashAddress('subject@example.com'))->count())->toBe(0)
        ->and((new MailLogPrivacyContributor)->export(PrivacySubject::forEmail('subject@example.com'))->data)->toBe([]);
});

it('does nothing for a subject the log has never mailed', function (): void {
    // Catches: erasure touching unrelated rows when nothing matches.
    Notification::route('mail', 'someone@example.com')->notify(new MailLogTestNotification);

    $receipt = (new MailLogPrivacyContributor)->erase(PrivacySubject::forEmail('nobody@example.com'), PrivacyErasureMode::Delete);

    expect($receipt->affectedRecords)->toBe(0)
        ->and(MailLogEntry::query()->count())->toBe(1)
        ->and((new MailLogPrivacyContributor)->contributor())->toBe('mail-log')
        ->and((new MailLogPrivacyContributor)->retainsSuppressionMarker())->toBeFalse();
});
