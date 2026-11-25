<?php

declare(strict_types=1);

use Capell\Core\Data\Privacy\PrivacySubject;
use Capell\MailLog\Actions\EraseMailLogPrivacyDataAction;
use Capell\MailLog\Actions\PurgeMailLogAction;
use Capell\MailLog\Enums\HeldOutboundMessageStatus;
use Capell\MailLog\Models\OutboundHeldMessage;
use Capell\MailLog\Settings\MailLogSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

beforeEach(function (): void {
    config()->set('mail-log.breaker.suspicious_hourly_limit', 5);
});

/**
 * Sends enough raw mail from the unattributed source to trip its breaker, then one held message
 * per recipient list given. Returns the held rows keyed by their first recipient.
 *
 * @param  list<list<string>>  $recipientLists
 * @return array<string, OutboundHeldMessage>
 */
function holdMessagesFor(array $recipientLists): array
{
    foreach (range(1, 5) as $n) {
        Mail::raw('Filler ' . $n, static fn ($message) => $message->to('filler@example.com')->subject('Filler'));
    }

    foreach ($recipientLists as $recipients) {
        Mail::raw('Private body for ' . $recipients[0], static fn ($message) => $message->to($recipients)->subject('Held'));
    }

    $held = [];

    foreach (OutboundHeldMessage::query()->orderBy('id')->get() as $index => $row) {
        $held[$recipientLists[$index][0]] = $row;
    }

    return $held;
}

function rawHeldPayload(OutboundHeldMessage $row): ?string
{
    $payload = DB::table($row->getTable())->where('id', $row->id)->value('payload');

    return is_string($payload) ? $payload : null;
}

it('purges held messages older than the retention period, discarding them like an admin discard, and keeps recent ones', function (): void {
    // Catches: a held message, with its encrypted body and addresses, living forever because retention only covered the log.
    $settings = resolve(MailLogSettings::class);
    $settings->retention_days = 30;
    $settings->save();

    $held = holdMessagesFor([['old@example.com'], ['recent@example.com']]);
    $held['old@example.com']->forceFill(['held_at' => now()->subDays(31)])->save();
    $held['recent@example.com']->forceFill(['held_at' => now()->subDays(29)])->save();

    PurgeMailLogAction::run();

    $old = $held['old@example.com']->refresh();
    $recent = $held['recent@example.com']->refresh();

    expect($old->status)->toBe(HeldOutboundMessageStatus::Discarded)
        ->and(rawHeldPayload($old))->toBeNull()
        ->and($old->decided_at)->not->toBeNull()
        ->and($recent->status)->toBe(HeldOutboundMessageStatus::Held)
        ->and(rawHeldPayload($recent))->not->toBeNull();
});

it('discards held messages for an erased address, whether it was a recipient or a copy, and leaves unrelated ones', function (): void {
    // Catches: erasure removing the log rows but leaving a held message that still carries the person's address and body.
    $held = holdMessagesFor([['subject@example.com'], ['other@example.com', 'subject@example.com'], ['unrelated@example.com']]);

    $count = EraseMailLogPrivacyDataAction::run(PrivacySubject::forEmail('Subject@Example.com'));

    $erased = [$held['subject@example.com']->refresh(), $held['other@example.com']->refresh()];
    $unrelated = $held['unrelated@example.com']->refresh();

    expect($count)->toBeGreaterThanOrEqual(0)
        ->and(collect($erased)->pluck('status')->unique()->all())->toBe([HeldOutboundMessageStatus::Discarded])
        ->and(collect($erased)->map(rawHeldPayload(...))->filter()->all())->toBe([])
        ->and(json_encode(DB::table($unrelated->getTable())->get(), JSON_THROW_ON_ERROR))->not->toContain('subject@example.com')
        ->and($unrelated->status)->toBe(HeldOutboundMessageStatus::Held)
        ->and(rawHeldPayload($unrelated))->not->toBeNull();
});

it('purges a held message stuck in sending past the retention period without ever sending it, and keeps a recent one', function (): void {
    // Catches: a release that died mid-send leaving a Sending row whose encrypted body and addresses survive retention forever.
    $settings = resolve(MailLogSettings::class);
    $settings->retention_days = 30;
    $settings->save();

    $held = holdMessagesFor([['stuck@example.com'], ['inflight@example.com']]);
    $held['stuck@example.com']->forceFill(['status' => HeldOutboundMessageStatus::Sending, 'held_at' => now()->subDays(31)])->save();
    $held['inflight@example.com']->forceFill(['status' => HeldOutboundMessageStatus::Sending, 'held_at' => now()->subDays(1)])->save();

    Mail::fake();

    PurgeMailLogAction::run();

    $stuck = $held['stuck@example.com']->refresh();
    $inflight = $held['inflight@example.com']->refresh();

    Mail::assertNothingOutgoing();

    expect($stuck->status)->toBe(HeldOutboundMessageStatus::Discarded)
        ->and(rawHeldPayload($stuck))->toBeNull()
        ->and($stuck->recipient_hashes)->toBeNull()
        ->and($stuck->decided_at)->not->toBeNull()
        ->and($inflight->status)->toBe(HeldOutboundMessageStatus::Sending)
        ->and(rawHeldPayload($inflight))->not->toBeNull();
});

it('discards a sending held message for an erased address', function (): void {
    // Catches: erasure leaving a crashed-release Sending row that still carries the person's address and body.
    $held = holdMessagesFor([['subject@example.com'], ['unrelated@example.com']]);
    $held['subject@example.com']->forceFill(['status' => HeldOutboundMessageStatus::Sending])->save();

    EraseMailLogPrivacyDataAction::run(PrivacySubject::forEmail('subject@example.com'));

    $erased = $held['subject@example.com']->refresh();

    expect($erased->status)->toBe(HeldOutboundMessageStatus::Discarded)
        ->and(rawHeldPayload($erased))->toBeNull()
        ->and($erased->recipient_hashes)->toBeNull()
        ->and($held['unrelated@example.com']->refresh()->status)->toBe(HeldOutboundMessageStatus::Held);
});
