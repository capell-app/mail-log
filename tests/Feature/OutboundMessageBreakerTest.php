<?php

declare(strict_types=1);

use Capell\Core\Data\Messaging\OutboundMessageSourceData;
use Capell\Core\Enums\Messaging\OutboundMessageKind;
use Capell\MailLog\Actions\AlertAdminsOfHeldOutboundMessagesAction;
use Capell\MailLog\Actions\ReleaseHeldOutboundMessagesAction;
use Capell\MailLog\Actions\SetOutboundMessageBreakerAction;
use Capell\MailLog\Enums\HeldOutboundMessageStatus;
use Capell\MailLog\Enums\OutboundMessageHoldReason;
use Capell\MailLog\Filament\Resources\OutboundHeldMessages\Pages\ListOutboundHeldMessages;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\OutboundHeldMessage;
use Capell\MailLog\Models\OutboundMessageBreaker;
use Capell\MailLog\Models\OutboundMessageSource;
use Capell\MailLog\Notifications\OutboundMessagesHeldNotification;
use Capell\MailLog\Support\MessageSourceName;
use Capell\MailLog\Tests\Fixtures\GlobalReaderUser;
use Capell\MailLog\Tests\Fixtures\MailLogGreetingNotification;
use Capell\MailLog\Tests\Fixtures\MailLogTestMailable;
use Capell\MailLog\Tests\Fixtures\MemberMagicLinkNotification;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Message;

// The fail-closed scenario drops held-message storage before sending another mail burst.
uses(UsesIsolatedMigrationDatabase::class);

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config()->set('mail-log.breaker.suspicious_hourly_limit', 5);
    Http::fake();
});

afterEach(function (): void {
    ResetPassword::$createUrlCallback = null;
});

function breakerAdmin(): User
{
    $user = test()->createUserWithRole('super_admin');

    if (! $user instanceof User) {
        throw new UnexpectedValueException('Expected a test user.');
    }

    return $user;
}

/** @return Collection<int, SentMessage> */
function deliveredMail(): Collection
{
    $transport = Mail::mailer('array')->getSymfonyTransport();

    if (! $transport instanceof ArrayTransport) {
        throw new UnexpectedValueException('Expected the array mail transport.');
    }

    return $transport->messages();
}

function subjectOf(SentMessage $sent): ?string
{
    $message = $sent->getOriginalMessage();
    $subject = $message instanceof Message ? $message->getHeaders()->getHeaderBody('Subject') : null;

    return is_string($subject) ? $subject : null;
}

function textOf(?SentMessage $sent): ?string
{
    $message = $sent?->getOriginalMessage();
    $text = $message instanceof Email ? $message->getTextBody() : null;

    return is_string($text) ? $text : null;
}

function sendRawMail(int $count, string $prefix = 'Raw'): void
{
    foreach (range(1, $count) as $n) {
        Mail::raw('Body ' . $n, static fn ($message) => $message->to('person@example.com')->subject($prefix . ' ' . $n));
    }
}

function heldAlertsFor(User $admin): int
{
    return $admin->notifications()->get()
        ->filter(static fn ($notification): bool => ($notification->data['title'] ?? null) === __('capell-mail-log::package.breaker.alert.title'))
        ->count();
}

it('holds a burst of raw mail from an unattributed source before the transport and alerts administrators once, not by mail', function (): void {
    // Catches: injected Mail::raw() spam going out unchecked, being dropped instead of kept, or alerting by the held channel.
    $admin = breakerAdmin();
    config()->set('mail-log.breaker.alerts.mail_to', ['security@example.com']);
    config()->set('mail-log.breaker.alerts.slack_webhook_url', 'https://hooks.slack.test/T000/B000');

    sendRawMail(8);

    $held = OutboundHeldMessage::query()->orderBy('id')->get();

    expect(deliveredMail())->toHaveCount(5)
        ->and($held)->toHaveCount(3)
        ->and($held->pluck('status')->unique()->all())->toBe([HeldOutboundMessageStatus::Held])
        ->and($held->first()?->reason)->toBe(OutboundMessageHoldReason::Suspicious)
        ->and($held->every(static fn (OutboundHeldMessage $message): bool => $message->isReleasable()))->toBeTrue()
        ->and(OutboundMessageBreaker::query()->sole()->scope_key)->toBe('unattributed|-|mail')
        ->and(heldAlertsFor($admin))->toBe(1)
        ->and(deliveredMail()->filter(static fn (SentMessage $sent): bool => str_contains($sent->toString(), 'security@example.com')))->toBeEmpty();

    Http::assertSentCount(1);
});

it('sends normal traffic from an established source without holding anything', function (): void {
    // Catches: limits so tight, or the new-source rule so broad, that ordinary site mail is held.
    Mail::to('person@example.com')->send(new MailLogTestMailable);
    OutboundMessageSource::query()->sole()->forceFill(['first_seen_at' => now()->subDays(3), 'hourly_baseline' => 10])->save();

    foreach (range(1, 30) as $n) {
        Mail::to('person' . $n . '@example.com')->send(new MailLogTestMailable);
    }

    expect(deliveredMail())->toHaveCount(31)
        ->and(OutboundHeldMessage::query()->count())->toBe(0)
        ->and(OutboundMessageBreaker::query()->count())->toBe(0);
});

it('holds a spike from an established source when the spike multiplier is configured as an integer', function (): void {
    // Catches: Config::float() refusing the integer 10 the shipped config uses, which threw inside the breaker,
    // so every message from a source with a baseline was sent unguarded and left out of the mail log.
    // The spike trips the source, so the message after it is held as SourceHeld.
    config()->set('mail-log.breaker.spike_multiplier', 2);
    config()->set('mail-log.breaker.spike_floor', 3);
    Mail::to('person@example.com')->send(new MailLogTestMailable);
    OutboundMessageSource::query()->sole()->forceFill(['first_seen_at' => now()->subDays(3), 'hourly_baseline' => 1])->save();

    foreach (range(1, 4) as $n) {
        Mail::to('person' . $n . '@example.com')->send(new MailLogTestMailable);
    }

    expect(OutboundHeldMessage::query()->pluck('reason')->all())->toBe([OutboundMessageHoldReason::Spike, OutboundMessageHoldReason::SourceHeld])
        ->and(MailLogEntry::query()->count())->toBe(3);
});

it('releases exactly the held messages, each once, however often release is asked for', function (): void {
    // Catches: a release resending already-sent rows, sending other messages, or a double click sending twice.
    sendRawMail(8);
    $ids = OutboundHeldMessage::query()->get()->map(static fn (OutboundHeldMessage $message): int => $message->id)->all();
    $before = deliveredMail()->count();

    $first = ReleaseHeldOutboundMessagesAction::run($ids);
    $second = ReleaseHeldOutboundMessagesAction::run($ids);

    $released = deliveredMail()->slice($before)->map(subjectOf(...))->values()->all();

    expect($first)->toBe(3)
        ->and($second)->toBe(0)
        ->and($released)->toBe(['Raw 6', 'Raw 7', 'Raw 8'])
        ->and(textOf(deliveredMail()->last()))->toBe('Body 8')
        ->and(OutboundHeldMessage::query()->pluck('status')->unique()->all())->toBe([HeldOutboundMessageStatus::Released])
        ->and(OutboundHeldMessage::query()->whereNotNull('payload')->count())->toBe(0);
});

it('releases a message held by an earlier release, whose payload was stored as the encrypted string cast wrote it', function (): void {
    // Catches: the payload cast changing the stored format, which would strand rows held before an upgrade.
    sendRawMail(6);
    $held = OutboundHeldMessage::query()->firstOrFail();
    $legacy = Crypt::encryptString(serialize($held->payload));
    DB::table($held->getTable())->where('id', $held->id)->update(['payload' => $legacy]);
    $before = deliveredMail()->count();

    $sent = ReleaseHeldOutboundMessagesAction::run([$held->id]);

    expect($sent)->toBe(1)
        ->and(deliveredMail()->count())->toBe($before + 1)
        ->and($held->fresh()?->status)->toBe(HeldOutboundMessageStatus::Released);
});

it('keeps a held message held, and logs it, when its payload cannot be decrypted', function (): void {
    // Catches: an unreadable payload being sent as an empty message or marked released.
    sendRawMail(6);
    $held = OutboundHeldMessage::query()->firstOrFail();
    DB::table($held->getTable())->where('id', $held->id)->update(['payload' => 'not-an-encrypted-value']);

    $sent = ReleaseHeldOutboundMessagesAction::run([$held->id]);

    expect($sent)->toBe(0)
        ->and($held->fresh()?->status)->toBe(HeldOutboundMessageStatus::Held);
});

it('keeps sign-in mail flowing while another source is held and everything else is paused', function (): void {
    // Catches: an attack through one source, or the global pause, blocking password resets for everyone.
    ResetPassword::createUrlUsing(static fn (): string => 'https://example.com/reset');
    $user = breakerAdmin();
    sendRawMail(8);
    SetOutboundMessageBreakerAction::run(OutboundMessageBreaker::GLOBAL_SCOPE, true);
    $before = deliveredMail()->count();

    $user->notify(new ResetPassword('token'));
    Mail::to('person@example.com')->send(new MailLogTestMailable);

    $after = deliveredMail()->slice($before)->values();

    expect($after)->toHaveCount(1)
        ->and(MailLogEntry::query()->latest('id')->first()?->notification_class)->toBe(ResetPassword::class)
        ->and(OutboundHeldMessage::query()->latest('id')->first()?->source_key)->toBe('mailable|' . MailLogTestMailable::class . '|mail')
        ->and(OutboundHeldMessage::query()->latest('id')->first()?->reason)->toBe(OutboundMessageHoldReason::Paused);
});

it('lets only administrators who may manage held messages release them from the admin page', function (): void {
    // Catches: a mail-log reader without the manage permission, or anyone signed in, releasing spam the breaker stopped.
    sendRawMail(6);
    $held = OutboundHeldMessage::query()->sole();
    $before = deliveredMail()->count();
    test()->actingAsUser();

    Livewire::test(ListOutboundHeldMessages::class)->assertForbidden();

    // A global administrator who may read the mail log but not manage held messages.
    $created = test()->createUser();
    $reader = $created instanceof User ? GlobalReaderUser::query()->find($created->getKey()) : null;

    if (! $reader instanceof GlobalReaderUser) {
        throw new UnexpectedValueException('Expected a test user.');
    }

    $reader->givePermissionTo(Permission::findOrCreate('View:MailLogEntry', 'web'));

    expect(Gate::forUser($reader)->allows('viewAny', OutboundHeldMessage::class))->toBeTrue()
        ->and(Gate::forUser($reader)->allows('manage', OutboundHeldMessage::class))->toBeFalse();

    test()->actingAs(breakerAdmin());

    Livewire::test(ListOutboundHeldMessages::class)
        ->assertCanSeeTableRecords([$held])
        ->callTableAction('release', $held)
        ->assertHasNoTableActionErrors();

    expect(deliveredMail()->count())->toBe($before + 1)
        ->and($held->fresh()?->status)->toBe(HeldOutboundMessageStatus::Released);
});

it("does not let raw mail skip the check or pose as sign-in mail by setting Laravel's notification data key", function (): void {
    // Catches: injected code adding __laravel_notification to raw mail data to bypass the breaker or the global pause.
    SetOutboundMessageBreakerAction::run(OutboundMessageBreaker::GLOBAL_SCOPE, true);

    foreach (range(1, 3) as $n) {
        Mail::send([], ['__laravel_notification' => ResetPassword::class], static fn ($message) => $message->to('person@example.com')->subject('Spoof ' . $n)->text('Body'));
    }

    Notification::route('mail', 'person@example.com')->notifyNow(new OutboundMessagesHeldNotification('Attacker text', 'https://example.com'));

    expect(deliveredMail())->toBeEmpty()
        ->and(OutboundHeldMessage::query()->count())->toBe(4)
        ->and(OutboundHeldMessage::query()->where('source_key', 'unattributed|-|mail')->count())->toBe(3);
});

it('sends again from a resumed source instead of tripping on the count that held it', function (): void {
    // Catches: resuming a source leaving its hour count in place, so the next message is held and alerted again.
    sendRawMail(8);
    SetOutboundMessageBreakerAction::run('unattributed|-|mail', false);
    $before = deliveredMail()->count();

    sendRawMail(2, 'After');

    expect(deliveredMail()->count())->toBe($before + 2)
        ->and(OutboundMessageBreaker::query()->count())->toBe(0);
});

it('does not send a message it decided to hold when the held message cannot be stored', function (): void {
    // Catches: the breaker failing open, so a burst goes out whenever storing the held copy fails.
    sendRawMail(5);
    Schema::drop((new OutboundHeldMessage)->getTable());

    sendRawMail(3, 'Unstored');

    expect(deliveredMail())->toHaveCount(5);
});

it('lists held messages under a held tab with a badge and keeps released ones out of it', function (): void {
    // Catches: the held tab showing messages that were already decided, or a badge counting them.
    test()->actingAs(breakerAdmin());
    $makeHeldMessage = static fn (HeldOutboundMessageStatus $status): OutboundHeldMessage => OutboundHeldMessage::query()->create([
        'source_key' => 'mailable|tabs-test|mail',
        'reason' => OutboundMessageHoldReason::Paused,
        'status' => $status,
        'held_at' => now(),
    ]);
    $held = $makeHeldMessage(HeldOutboundMessageStatus::Held);
    $released = $makeHeldMessage(HeldOutboundMessageStatus::Released);
    $discarded = $makeHeldMessage(HeldOutboundMessageStatus::Discarded);

    $list = Livewire::test(ListOutboundHeldMessages::class)
        ->assertSeeText([
            __('capell-mail-log::package.tabs.all'),
            __('capell-mail-log::package.breaker.statuses.held'),
        ]);

    $page = $list->instance();
    throw_unless($page instanceof ListOutboundHeldMessages, LogicException::class);
    expect($page->getCachedTabs()['held']->getBadge())->toEqual(1)
        ->and($list->get('activeTab'))->toBe('held');

    $list->set('activeTab', 'held')
        ->assertCanSeeTableRecords([$held])
        ->assertCanNotSeeTableRecords([$released, $discarded]);

    $list->set('activeTab', 'all')
        ->assertCanSeeTableRecords([$held, $released, $discarded]);
});

it('releases a held notification in the language it was held in and forgets who it went to', function (): void {
    // Catches: a message from the German site going out in the language of the administrator who released it, and
    // its recipient code staying in the table after the message was sent.
    SetOutboundMessageBreakerAction::run(OutboundMessageBreaker::GLOBAL_SCOPE, true);
    App::setLocale('de');
    Notification::route('mail', 'person@example.com')->notifyNow(new MailLogGreetingNotification);
    App::setLocale('en');
    $held = OutboundHeldMessage::query()->sole();

    expect($held->recipient_hashes)->not->toBeNull()
        ->and(ReleaseHeldOutboundMessagesAction::run([$held->id]))->toBe(1);

    $sent = deliveredMail()->last();

    expect($sent instanceof SentMessage ? subjectOf($sent) : null)->toBe('Written in de')
        ->and($held->refresh()->recipient_hashes)->toBeNull();
});

it('warns when a held message could not be released', function (): void {
    // Catches: a release that sent nothing shown as a success.
    test()->actingAs(breakerAdmin());
    sendRawMail(6);
    $held = OutboundHeldMessage::query()->sole();
    DB::table($held->getTable())->where('id', $held->id)->update(['payload' => 'not-an-encrypted-value']);

    Livewire::test(ListOutboundHeldMessages::class)
        ->callTableAction('release', $held)
        ->assertNotified(FilamentNotification::make()
            ->title(__('capell-mail-log::package.breaker.actions.released', ['count' => 0, 'failed' => 1]))
            ->warning());
});

it('sends the sign-in mail of another package while everything is paused', function (): void {
    SetOutboundMessageBreakerAction::run(OutboundMessageBreaker::GLOBAL_SCOPE, true);

    Notification::route('mail', 'member@example.test')->notify(new MemberMagicLinkNotification);
    Notification::route('mail', 'member@example.test')->notify(new MailLogGreetingNotification);

    expect(deliveredMail())->toHaveCount(1)
        ->and(deliveredMail()->first()?->getOriginalMessage()->toString())->toContain('Your sign-in link')
        ->and(OutboundHeldMessage::query()->count())->toBe(1);
});

it('tells each administrator in their own language that messages are held', function (): void {
    $administrator = breakerAdmin();
    SetOutboundMessageBreakerAction::run(OutboundMessageBreaker::GLOBAL_SCOPE, true);
    app()->setLocale('de');

    AlertAdminsOfHeldOutboundMessagesAction::run(
        OutboundMessageBreaker::query()->sole(),
        new OutboundMessageSourceData(OutboundMessageKind::Unattributed, null, 'mail'),
    );

    expect(data_get($administrator->notifications()->value('data'), 'title'))->toBe(__('capell-mail-log::package.breaker.alert.title', [], 'en'))
        ->and(app()->getLocale())->toBe('de');
});

it('names the message behind a held source instead of the key it is stored under', function (): void {
    // Catches: an administrator reading "mailable|App\Mail\Offer|mail" in the list and in the choice of a source to resume.
    test()->actingAs(breakerAdmin());
    $key = 'mailable|' . MailLogTestMailable::class . '|mail';
    OutboundHeldMessage::query()->create([
        'source_key' => $key,
        'reason' => OutboundMessageHoldReason::Spike,
        'status' => HeldOutboundMessageStatus::Held,
        'held_at' => now(),
    ]);
    SetOutboundMessageBreakerAction::run($key, true);

    $name = MessageSourceName::fromKey($key);
    expect($name)->toContain('MailLogTestMailable')->not->toContain('|')
        ->and(MessageSourceName::fromKey('unattributed|-|mail'))->not->toContain('|')->not->toContain('-')
        ->and(MessageSourceName::fromKey('not-a-key'))->toBe('not-a-key');

    Livewire::test(ListOutboundHeldMessages::class)
        ->assertTableColumnFormattedStateSet('source_key', $name, OutboundHeldMessage::query()->sole())
        ->callAction('resumeSource', ['scope_key' => $key])
        ->assertHasNoActionErrors();

    expect(OutboundMessageBreaker::query()->where('scope_key', $key)->exists())->toBeFalse();
});
