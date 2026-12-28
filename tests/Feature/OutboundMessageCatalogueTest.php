<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Core\Actions\Messaging\DiscoverOutboundMessageSourcesAction;
use Capell\Core\Data\Messaging\OutboundMessageOriginData;
use Capell\Core\Data\Messaging\OutboundMessageSourceData;
use Capell\Core\Enums\Messaging\OutboundMessageKind;
use Capell\Core\Events\InstalledRuntimeRefreshed;
use Capell\Core\Facades\CapellCore;
use Capell\MailLog\Actions\CaptureOutboundMessageAction;
use Capell\MailLog\Catalogue\FrameworkMessageSources;
use Capell\MailLog\Filament\Resources\OutboundMessageSources\Pages\ListOutboundMessageSources;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\OutboundMessageSource;
use Capell\MailLog\Policies\OutboundMessageSourcePolicy;
use Capell\MailLog\Tests\Fixtures\MailLogTestMailable;
use Capell\MailLog\Tests\Fixtures\MailLogTestNotification;
use Capell\MailLog\Tests\Fixtures\QueuedMailLogTestNotification;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Notifications\DatabaseNotification as FilamentDatabaseNotification;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class, WithConsoleEvents::class);

function fakeDiscoveredSources(OutboundMessageSourceData ...$sources): void
{
    DiscoverOutboundMessageSourcesAction::shouldRun()->andReturn(array_values($sources));
}

function catalogueUser(?string $role = null): User
{
    $user = $role === null ? test()->createUser() : test()->createUserWithRole($role);

    if (! $user instanceof User) {
        throw new UnexpectedValueException('Expected a test user.');
    }

    return $user;
}

function testNotificationSource(?string $channel = null): OutboundMessageSourceData
{
    return new OutboundMessageSourceData(OutboundMessageKind::Notification, MailLogTestNotification::class, $channel, 'capell-app/mail-log');
}

it('lists a package notification found in installed code before it is ever sent, once however often discovery runs', function (): void {
    // Catches: the catalogue only learning about a message when it is first sent, or a rerun of discovery duplicating rows.
    fakeDiscoveredSources(testNotificationSource());

    Artisan::call('capell:mail-log-discover');
    Artisan::call('capell:mail-log-discover');

    $source = OutboundMessageSource::query()->sole();

    expect($source->source_class)->toBe(MailLogTestNotification::class)
        ->and($source->channel)->toBeNull()
        ->and($source->owning_package)->toBe('capell-app/mail-log')
        ->and($source->discovered_statically)->toBeTrue()
        ->and($source->send_count)->toBe(0)
        ->and($source->last_sent_at)->toBeNull()
        ->and($source->isNew())->toBeFalse();
});

it('reads installed code for messages when a package is turned on, and not each time the site starts', function (): void {
    // Catches: every request and command reading all installed code, which took 40 MB with every package on.
    fakeDiscoveredSources(testNotificationSource());
    $package = CapellCore::getPackage('capell-app/mail-log');

    event(new InstalledRuntimeRefreshed($package, applicationStarting: true));
    expect(OutboundMessageSource::query()->count())->toBe(0);

    event(new InstalledRuntimeRefreshed($package));
    expect(OutboundMessageSource::query()->count())->toBe(1);
});

it('marks a source discovered after the first baseline as new and tells administrators once', function (): void {
    // Catches: an upgrade adding an email silently, or every discovery run announcing it again.
    $admin = catalogueUser('super_admin');
    $mailable = new OutboundMessageSourceData(OutboundMessageKind::Mailable, MailLogTestMailable::class, 'mail', 'capell-app/mail-log');
    DiscoverOutboundMessageSourcesAction::shouldRun()->andReturn([$mailable], [$mailable, testNotificationSource()]);

    Artisan::call('capell:mail-log-discover');
    Artisan::call('capell:mail-log-discover');
    Artisan::call('capell:mail-log-discover');

    expect(OutboundMessageSource::query()->where('source_class', MailLogTestNotification::class)->sole()->isNew())->toBeTrue()
        ->and(OutboundMessageSource::query()->where('source_class', MailLogTestMailable::class)->sole()->isNew())->toBeFalse()
        ->and($admin->notifications()->count())->toBe(1);
});

it('creates exactly one catalogue row and one admin notification the first time a source is sent, without holding it', function (): void {
    // Catches: a row or an alert per send instead of per source, or a new source being held back.
    $admin = catalogueUser('super_admin');
    $bystander = catalogueUser();

    Notification::route('mail', 'person@example.com')->notify(new MailLogTestNotification);
    Notification::route('mail', 'other@example.com')->notify(new MailLogTestNotification);

    $source = OutboundMessageSource::query()->where('source_class', MailLogTestNotification::class)->sole();

    expect($source->source_key)->toBe('notification|' . MailLogTestNotification::class . '|mail')
        ->and($source->channel)->toBe('mail')
        ->and($source->send_count)->toBe(2)
        ->and($source->last_sent_at)->not->toBeNull()
        ->and($source->isNew())->toBeTrue()
        ->and(MailLogEntry::query()->count())->toBe(2)
        ->and(MailLogEntry::query()->pluck('source_key')->unique()->all())->toBe([$source->source_key])
        ->and($admin->notifications()->count())->toBe(1)
        ->and($bystander->notifications()->count())->toBe(0);
});

it('counts a notification sent inside the caller\'s transaction only once that transaction commits', function (): void {
    // Catches: the send count written inside the caller's transaction, which holds the source row
    // lock for the caller's whole transaction, and whose lock or snapshot conflict ends that
    // transaction after the message has gone (production: "There is no active transaction").
    $countInside = DB::transaction(function (): mixed {
        Notification::route('mail', 'person@example.com')->notify(new MailLogTestNotification);

        return OutboundMessageSource::query()->where('source_class', MailLogTestNotification::class)->value('send_count');
    });

    expect($countInside)->toBe(0)
        ->and(OutboundMessageSource::query()->where('source_class', MailLogTestNotification::class)->sole()->send_count)->toBe(1);
});

it('fills in the channel of a discovered notification on its first send instead of raising it as new', function (): void {
    // Catches: every pre-listed notification alerting administrators on its first real send.
    $admin = catalogueUser('super_admin');
    fakeDiscoveredSources(testNotificationSource());
    Artisan::call('capell:mail-log-discover');

    Notification::route('mail', 'person@example.com')->notify(new MailLogTestNotification);

    $source = OutboundMessageSource::query()->where('source_class', MailLogTestNotification::class)->sole();

    expect($source->channel)->toBe('mail')
        ->and($source->send_count)->toBe(1)
        ->and($admin->notifications()->count())->toBe(0);
});

it('keeps raw mail with no class as its own unattributed source', function (): void {
    // Catches: injected Mail::raw() sends hiding among attributed mail, which a later rate limit must single out.
    Mail::raw('Plain body', static fn ($message) => $message->to('person@example.com')->subject('Raw'));

    $source = OutboundMessageSource::query()->sole();

    expect($source->kind)->toBe(OutboundMessageKind::Unattributed)
        ->and($source->source_key)->toBe('unattributed|-|mail')
        ->and(MailLogEntry::query()->sole()->source_key)->toBe('unattributed|-|mail');
});

it('attributes a queued notification to the queued job that sent it', function (): void {
    // Catches: queued mail being logged with no origin, so a burst from a worker could not be traced.
    config()->set('queue.default', 'sync');

    Notification::route('mail', 'person@example.com')->notify(new QueuedMailLogTestNotification);

    $entry = MailLogEntry::query()->sole();

    expect($entry->origin_type)->toBe(OutboundMessageOriginData::JOB)
        ->and($entry->origin_name)->toBe(QueuedMailLogTestNotification::class)
        ->and($entry->owning_package)->toBe('capell-app/mail-log');
});

it('attributes mail sent from a console command to that command and pops it afterwards', function (): void {
    // Catches: command-sent mail being unattributed, or a finished command still claiming later mail.
    Artisan::command('mail-log:test-send', function (): void {
        Mail::to('person@example.com')->send(new MailLogTestMailable);
    });

    Artisan::call('mail-log:test-send');
    Mail::to('person@example.com')->send(new MailLogTestMailable);

    [$fromCommand, $afterCommand] = MailLogEntry::query()->orderBy('id')->get()->all();

    expect($fromCommand->origin_type)->toBe(OutboundMessageOriginData::COMMAND)
        ->and($fromCommand->origin_name)->toBe('mail-log:test-send')
        ->and($afterCommand->origin_type)->toBe(OutboundMessageOriginData::UNKNOWN);
});

it('keeps a source reviewed once an administrator marks it, and lists never-sent sources', function (): void {
    // Catches: the review action not persisting, or the catalogue page hiding sources that were never sent.
    fakeDiscoveredSources(new OutboundMessageSourceData(OutboundMessageKind::Mailable, MailLogTestMailable::class, 'mail', 'capell-app/mail-log'));
    Artisan::call('capell:mail-log-discover');
    Notification::route('mail', 'person@example.com')->notify(new MailLogTestNotification);

    $new = OutboundMessageSource::query()->where('source_class', MailLogTestNotification::class)->sole();
    $neverSent = OutboundMessageSource::query()->where('source_class', MailLogTestMailable::class)->sole();
    $admin = catalogueUser('super_admin');
    test()->actingAs($admin);

    Livewire::test(ListOutboundMessageSources::class)
        ->assertCanSeeTableRecords([$new, $neverSent])
        ->callTableAction('markReviewed', $new)
        ->assertHasNoTableActionErrors();

    $reviewed = $new->fresh();

    expect($reviewed?->isNew())->toBeFalse()
        ->and($reviewed?->reviewed_by)->toBe($admin->getKey())
        ->and(OutboundMessageSource::query()->whereKey($new->getKey())->value('reviewed_at'))->not->toBeNull();

    Notification::route('mail', 'person@example.com')->notify(new MailLogTestNotification);

    expect($new->fresh()?->isNew())->toBeFalse();
});

it('refuses the review action to a user who cannot read the mail log', function (): void {
    // Catches: any signed-in user clearing the New flag that warns administrators.
    Notification::route('mail', 'person@example.com')->notify(new MailLogTestNotification);
    test()->actingAsUser();

    expect(OutboundMessageSource::query()->sole()->isNew())->toBeTrue();

    Livewire::test(ListOutboundMessageSources::class)->assertForbidden();
});

it('records a framework notification as already reviewed and never alerts about it', function (): void {
    // Catches: Filament's own admin-panel notifications showing as New and alerting administrators about themselves.
    $admin = catalogueUser('super_admin');
    $source = new OutboundMessageSourceData(OutboundMessageKind::Notification, FilamentDatabaseNotification::class, 'database');

    expect(CaptureOutboundMessageAction::run($source))->toBeTrue();

    $row = OutboundMessageSource::query()->sole();

    expect($row->source_class)->toBe(FilamentDatabaseNotification::class)
        ->and($row->isNew())->toBeFalse()
        ->and($admin->notifications()->count())->toBe(0)
        ->and(FrameworkMessageSources::includes(MailLogTestNotification::class))->toBeFalse()
        ->and(FrameworkMessageSources::includes(ResetPassword::class))->toBeTrue();
});

it('needs the review permission, not only read access, to mark a source reviewed', function (): void {
    // Catches: anyone who can read the catalogue clearing the New warning on a source.
    Notification::route('mail', 'person@example.com')->notify(new MailLogTestNotification);
    $source = OutboundMessageSource::query()->sole();
    $reviewer = catalogueUser('super_admin');
    $policy = new OutboundMessageSourcePolicy;
    $permission = FilamentShield::defaultPermissionKeyBuilder(
        affix: 'review',
        separator: Utils::getConfig()->permissions->separator,
        subject: OutboundMessageSourcePolicy::SUBJECT,
        case: Utils::getConfig()->permissions->case,
    );

    expect($permission)->toBe('Review:OutboundMessageSource')
        ->and($policy->review($reviewer, $source))->toBeFalse();

    Permission::findOrCreate($permission);
    $reviewer->givePermissionTo($permission);

    expect($policy->review($reviewer->fresh() ?? $reviewer, $source))->toBeTrue();
});
