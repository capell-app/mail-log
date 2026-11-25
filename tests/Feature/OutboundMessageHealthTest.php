<?php

declare(strict_types=1);

use Capell\MailLog\Actions\EvaluateOutboundMessageHealthAction;
use Capell\MailLog\Actions\RenderMailHealthDigestSectionAction;
use Capell\MailLog\Actions\SetOutboundMessageSourceHealthThresholdsAction;
use Capell\MailLog\Enums\MailLogStatus;
use Capell\MailLog\Filament\Resources\OutboundMessageSources\Pages\ListOutboundMessageSources;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\OutboundMessageSource;
use Capell\MailLog\Policies\OutboundMessageSourcePolicy;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

const HEALTH_SOURCE = 'mailable|App\\Mail\\Newsletter|mail';

function healthAdmin(): User
{
    $user = test()->createUserWithRole('super_admin');

    if (! $user instanceof User) {
        throw new UnexpectedValueException('Expected a test user.');
    }

    return $user;
}

/** @param  array<string, mixed>  $attributes */
function healthSource(array $attributes = []): OutboundMessageSource
{
    return OutboundMessageSource::query()->create([
        'source_key' => HEALTH_SOURCE,
        'kind' => 'mailable',
        'source_class' => 'App\\Mail\\Newsletter',
        'channel' => 'mail',
        'first_seen_at' => now()->subDays(30),
        'reviewed_at' => now()->subDays(29),
        'last_sent_at' => now()->subMinutes(5),
        ...$attributes,
    ]);
}

/** Entries a source made at one moment: `$sent` accepted by the transport (the first `$bounced` then bounced, the next `$complained` drew a complaint) and `$failed` refused. */
function healthEntries(int $sent, int $bounced = 0, int $failed = 0, int $complained = 0, ?CarbonImmutable $at = null, string $key = HEALTH_SOURCE): void
{
    $at ??= CarbonImmutable::now()->subHour();

    for ($n = 1; $n <= $sent; $n++) {
        $didBounce = $n <= $bounced;
        $didComplain = ! $didBounce && $n <= $bounced + $complained;

        MailLogEntry::query()->create([
            'uuid' => (string) Str::uuid(),
            'source_key' => $key,
            'status' => $didBounce ? MailLogStatus::Bounced : ($didComplain ? MailLogStatus::Complained : MailLogStatus::Sent),
            'sent_at' => $at,
            'bounced_at' => $didBounce ? $at : null,
            'complained_at' => $didComplain ? $at : null,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    for ($n = 0; $n < $failed; $n++) {
        MailLogEntry::query()->create(['uuid' => (string) Str::uuid(), 'source_key' => $key, 'status' => MailLogStatus::Failed, 'failed_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
    }
}

function healthRow(): OutboundMessageSource
{
    return OutboundMessageSource::query()->where('source_key', HEALTH_SOURCE)->sole();
}

function healthNotifications(User $admin, string $kind): int
{
    $needle = (string) __('capell-mail-log::package.source_health.notification.' . ($kind === 'alert' ? 'alert_title' : 'recovered_title'), ['source' => 'Newsletter']);

    return $admin->notifications()->get()->filter(static fn ($notification): bool => ($notification->data['title'] ?? null) === $needle)->count();
}

it('alerts administrators once when a bounce rate crosses its limit, however many messages follow', function (): void {
    // Catches: an alert per evaluation or per message, which would bury administrators while a source keeps bouncing.
    $admin = healthAdmin();
    healthSource();
    healthEntries(sent: 40, bounced: 8);

    $first = EvaluateOutboundMessageHealthAction::run();
    healthEntries(sent: 60, bounced: 20);
    $second = EvaluateOutboundMessageHealthAction::run();
    $third = EvaluateOutboundMessageHealthAction::run();

    expect($first)->toBe(['opened' => 1, 'resolved' => 0])
        ->and($second)->toBe(['opened' => 0, 'resolved' => 0])
        ->and($third)->toBe(['opened' => 0, 'resolved' => 0])
        ->and(healthNotifications($admin, 'alert'))->toBe(1)
        ->and(array_keys(healthRow()->health_incidents ?? []))->toBe(['bounce_rate']);
});

it('sends one recovery notice when the source is back inside its limits, and none after', function (): void {
    // Catches: an incident that never closes, or a recovery notice repeated on every run.
    $admin = healthAdmin();
    healthSource();
    healthEntries(sent: 40, bounced: 8);
    EvaluateOutboundMessageHealthAction::run();

    healthEntries(sent: 400);
    $recovered = EvaluateOutboundMessageHealthAction::run();
    $again = EvaluateOutboundMessageHealthAction::run();

    expect($recovered)->toBe(['opened' => 0, 'resolved' => 1])
        ->and($again)->toBe(['opened' => 0, 'resolved' => 0])
        ->and(healthNotifications($admin, 'recovered'))->toBe(1)
        ->and(healthNotifications($admin, 'alert'))->toBe(1)
        ->and(healthRow()->health_incidents)->toBeNull();
});

it('alerts for failures and spam complaints and sends one notice for a source that crosses two limits', function (): void {
    // Catches: complaint and failure rates not being judged, or one source producing a notice per metric.
    $admin = healthAdmin();
    healthSource();
    healthEntries(sent: 100, failed: 40, complained: 5);

    $result = EvaluateOutboundMessageHealthAction::run();

    expect($result['opened'])->toBe(2)
        ->and(array_keys(healthRow()->health_incidents ?? []))->toEqualCanonicalizing(['complaint_rate', 'failure_rate'])
        ->and(healthNotifications($admin, 'alert'))->toBe(1);
});

it('does not judge a source that has sent too few messages for a rate to mean anything', function (): void {
    // Catches: one bounce out of two messages raising a 50% alert.
    healthAdmin();
    healthSource();
    healthEntries(sent: 2, bounced: 1);

    expect(EvaluateOutboundMessageHealthAction::run())->toBe(['opened' => 0, 'resolved' => 0])
        ->and(healthRow()->health_incidents)->toBeNull();
});

it('uses a source limit an administrator set instead of the default', function (): void {
    // Catches: per-source limits being saved but ignored, or a stale default overriding them.
    healthAdmin();
    $source = healthSource();
    healthEntries(sent: 100, bounced: 8);

    SetOutboundMessageSourceHealthThresholdsAction::run($source, ['bounce_rate' => 10, 'complaint_rate' => 0.1, 'failure_rate' => 10, 'silence_hours' => 24]);

    expect(EvaluateOutboundMessageHealthAction::run()['opened'])->toBe(0)
        ->and($source->fresh()?->health_thresholds)->toEqual(['bounce_rate' => 10.0]);

    SetOutboundMessageSourceHealthThresholdsAction::run($source, ['bounce_rate' => 5]);

    expect($source->fresh()?->health_thresholds)->toBeNull()
        ->and(EvaluateOutboundMessageHealthAction::run()['opened'])->toBe(1);
});

it('alerts when a source that normally sends goes quiet, and recovers when it sends again', function (): void {
    // Catches: a stopped source (a broken scheduler, a removed listener) going unnoticed because it produces no failures.
    $admin = healthAdmin();
    $source = healthSource(['last_sent_at' => now()->subHours(30)]);

    foreach (range(2, 8) as $daysAgo) {
        healthEntries(sent: 10, at: CarbonImmutable::now()->subDays($daysAgo)->subHours(30));
    }

    $silent = EvaluateOutboundMessageHealthAction::run();
    $stillSilent = EvaluateOutboundMessageHealthAction::run();

    expect($silent)->toBe(['opened' => 1, 'resolved' => 0])
        ->and($stillSilent)->toBe(['opened' => 0, 'resolved' => 0])
        ->and(array_keys($source->fresh()->health_incidents ?? []))->toBe(['silence_hours'])
        ->and(healthNotifications($admin, 'alert'))->toBe(1);

    $source->forceFill(['last_sent_at' => now()->subMinute()])->save();

    expect(EvaluateOutboundMessageHealthAction::run())->toBe(['opened' => 0, 'resolved' => 1])
        ->and(healthNotifications($admin, 'recovered'))->toBe(1);
});

it('does not call a source silent when it never sent regularly, or when silence is switched off for it', function (): void {
    // Catches: every rarely used or retired message raising a silence alert.
    healthAdmin();
    healthSource(['last_sent_at' => now()->subDays(3)]);
    healthEntries(sent: 3, at: CarbonImmutable::now()->subDays(4));
    OutboundMessageSource::query()->create(['source_key' => 'mailable|App\\Mail\\Weekly|mail', 'kind' => 'mailable', 'source_class' => 'App\\Mail\\Weekly', 'channel' => 'mail', 'first_seen_at' => now()->subDays(30), 'reviewed_at' => now(), 'last_sent_at' => now()->subDays(3), 'health_thresholds' => ['silence_hours' => 0]]);
    healthEntries(sent: 70, at: CarbonImmutable::now()->subDays(4), key: 'mailable|App\\Mail\\Weekly|mail');

    expect(EvaluateOutboundMessageHealthAction::run())->toBe(['opened' => 0, 'resolved' => 0]);
});

it('renders the digest section with the real numbers for the day and leaves a mail-free day out', function (): void {
    // Catches: a digest section that is empty, shows zeros, or lists the wrong source's counts.
    healthSource(['health_incidents' => ['bounce_rate' => ['opened_at' => now()->toIso8601String(), 'value' => 20.0, 'limit' => 5.0]]]);
    healthEntries(sent: 40, bounced: 8, failed: 3);
    OutboundMessageSource::query()->create(['source_key' => 'notification|App\\Notifications\\Receipt|mail', 'kind' => 'notification', 'source_class' => 'App\\Notifications\\Receipt', 'channel' => 'mail', 'first_seen_at' => now()->subDays(30), 'reviewed_at' => now()]);
    healthEntries(sent: 12, key: 'notification|App\\Notifications\\Receipt|mail');

    $section = RenderMailHealthDigestSectionAction::run(CarbonImmutable::now()->subHour());

    expect($section)->toContain('52 sent, 3 failed, 8 bounced')
        ->and($section)->toContain('| Newsletter | 40 | 3 | 8 (20%)')
        ->and($section)->toContain('| Receipt | 12 | 0 | 0 (0%)')
        ->and($section)->toContain('Newsletter: Bounce rate');

    OutboundMessageSource::query()->update(['health_incidents' => null]);

    expect(RenderMailHealthDigestSectionAction::run(CarbonImmutable::now()->subDays(40)))->toBe('');
});

it('runs the health check from the scheduled command', function (): void {
    // Catches: the evaluation never being wired to the scheduler, so alerts exist but nothing raises them.
    healthAdmin();
    healthSource();
    healthEntries(sent: 40, bounced: 8);

    expect(Artisan::call('capell:mail-log-health'))->toBe(0)
        ->and(healthRow()->health_incidents)->not->toBeNull();
});

it('lets an administrator with the review permission change a source limit, and shows its health in the catalogue', function (): void {
    // Catches: the limits form not saving, or being offered to someone who may only read the catalogue.
    $admin = healthAdmin();
    $source = healthSource();
    healthEntries(sent: 40, bounced: 8);
    EvaluateOutboundMessageHealthAction::run();
    test()->actingAs($admin);

    Livewire::test(ListOutboundMessageSources::class)
        ->assertCanSeeTableRecords([$source])
        ->assertSee('Alerting');

    $policy = new OutboundMessageSourcePolicy;

    expect($policy->manageHealth($admin, $source))->toBeFalse();

    $admin->givePermissionTo(Permission::findOrCreate('Review:OutboundMessageSource'));

    expect($policy->manageHealth($admin->fresh() ?? $admin, $source))->toBeTrue();

    Livewire::test(ListOutboundMessageSources::class)
        ->callTableAction('editHealthLimits', $source, ['bounce_rate' => 30, 'complaint_rate' => 0.1, 'failure_rate' => 10, 'silence_hours' => 12])
        ->assertHasNoTableActionErrors();

    expect($source->fresh()?->health_thresholds)->toEqual(['bounce_rate' => 30.0, 'silence_hours' => 12.0]);
});
