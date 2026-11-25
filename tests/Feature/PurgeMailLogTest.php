<?php

declare(strict_types=1);

use Capell\MailLog\Actions\PurgeMailLogAction;
use Capell\MailLog\Enums\MailLogRecipientKind;
use Capell\MailLog\Enums\MailLogStatus;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\MailLogRecipient;
use Capell\MailLog\Settings\MailLogSettings;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Str;

function loggedMailAt(DateTimeInterface $createdAt, MailLogStatus $status = MailLogStatus::Sent): MailLogEntry
{
    $entry = MailLogEntry::query()->create([
        'uuid' => (string) Str::uuid(),
        'status' => $status,
        'subject' => 'Logged',
        'recipient_count' => 1,
    ]);
    $entry->forceFill(['created_at' => $createdAt])->save();
    $entry->recipients()->create(['kind' => MailLogRecipientKind::To, 'recipient_hash' => (string) MailLogRecipient::hashAddress('person@example.com')]);

    return $entry;
}

it('deletes rows and their recipients older than the retention setting and keeps newer ones', function (): void {
    // Catches: the retention setting being ignored, or recipient hashes outliving their message.
    $settings = resolve(MailLogSettings::class);
    $settings->retention_days = 30;
    $settings->save();

    $old = loggedMailAt(now()->subDays(31));
    $recent = loggedMailAt(now()->subDays(29));

    test()->artisan('capell:mail-log-prune')->assertSuccessful();

    expect(MailLogEntry::query()->pluck('id')->all())->toBe([$recent->id])
        ->and(MailLogRecipient::query()->where('mail_log_entry_id', $old->id)->count())->toBe(0)
        ->and(resolve(MailLogSettings::class)->last_purged_at)->not->toBeNull();
});

it('fails messages the mailer never confirmed once they pass the configured window', function (): void {
    // Catches: a worker that died mid-send leaving rows as sending forever.
    config()->set('mail-log.unconfirmed_after_minutes', 60);

    $stale = loggedMailAt(now()->subMinutes(61), MailLogStatus::Sending);
    $fresh = loggedMailAt(now()->subMinutes(5), MailLogStatus::Sending);

    test()->artisan('capell:mail-log-prune')->assertSuccessful();

    expect($stale->refresh()->status)->toBe(MailLogStatus::Failed)
        ->and($stale->error)->toBe(__('capell-mail-log::package.errors.unconfirmed'))
        ->and($fresh->refresh()->status)->toBe(MailLogStatus::Sending);
});

it('schedules the clean-up daily on one server', function (): void {
    // Catches: the purge never being scheduled, so rows are kept indefinitely.
    $event = collect(resolve(Schedule::class)->events())
        ->first(static fn ($event): bool => str_contains((string) $event->command, 'capell:mail-log-prune'));

    expect($event)->toBeInstanceOf(Event::class)
        ->and($event?->expression)->toBe('0 0 * * *')
        ->and($event?->onOneServer)->toBeTrue();
});

it('keeps purging in chunks until the backlog is gone', function (): void {
    // Catches: only the first chunk of a large backlog being deleted.
    $createdAt = now()->subDays(400)->toDateTimeString();
    $rows = array_map(static fn (int $index): array => [
        'uuid' => (string) Str::uuid(),
        'status' => MailLogStatus::Sent->value,
        'recipient_count' => 0,
        'created_at' => $createdAt,
        'updated_at' => $createdAt,
    ], range(1, 2001));

    foreach (array_chunk($rows, 500) as $chunk) {
        MailLogEntry::query()->insert($chunk);
    }

    $result = PurgeMailLogAction::run();

    expect($result->deleted)->toBe(2001)
        ->and(MailLogEntry::query()->count())->toBe(0);
});
