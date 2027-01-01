<?php

declare(strict_types=1);

use Capell\Admin\Notifications\ConfirmAddressNotification;
use Capell\MailLog\Actions\SetOutboundMessageSourceEngagementAction;
use Capell\MailLog\Contracts\RecipientSuppressionList;
use Capell\MailLog\Enums\MailLogRecipientKind;
use Capell\MailLog\Enums\MailLogStatus;
use Capell\MailLog\Enums\MailSuppressionReason;
use Capell\MailLog\Filament\Clusters\MailLogCluster;
use Capell\MailLog\Filament\Pages\SpamComplaintsPage;
use Capell\MailLog\Filament\Resources\MailLogEntries\Pages\ViewMailLogEntry;
use Capell\MailLog\Listeners\ApplyEngagementTrackingListener;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\MailLogRecipient;
use Capell\MailLog\Models\MailSuppression;
use Capell\MailLog\Models\OutboundMessageSource;
use Capell\MailLog\Policies\OutboundMessageSourcePolicy;
use Capell\MailLog\Tests\Fixtures\MailLogLoginCodeMailable;
use Capell\MailLog\Tests\Fixtures\MailLogTestMailable;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Auth\User as AuthUser;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\Headers;

uses(CreatesAdminUser::class);

function msSuppress(string $address, MailSuppressionReason $reason = MailSuppressionReason::Complaint): MailSuppression
{
    return MailSuppression::query()->create([
        'recipient_hash' => (string) MailLogRecipient::hashAddress($address),
        'reason' => $reason,
        'suppressed_at' => now(),
    ]);
}

/**
 * @return list<string> the addresses the array mailer actually received, across To, Cc and Bcc
 */
function msDelivered(): array
{
    $transport = Mail::mailer('array')->getSymfonyTransport();

    if (! $transport instanceof ArrayTransport) {
        throw new UnexpectedValueException('The array mailer is not using the array transport.');
    }

    $addresses = [];

    foreach ($transport->messages() as $sent) {
        if (! $sent instanceof SentMessage) {
            continue;
        }

        foreach ($sent->getEnvelope()->getRecipients() as $recipient) {
            $addresses[] = $recipient->getAddress();
        }
    }

    return $addresses;
}

it('does not send to a recipient on the suppression list and logs the attempt as suppressed', function (): void {
    // Catches: mail still going to an address that complained or hard-bounced, which damages the sending reputation.
    msSuppress('complainer@example.com');

    Mail::to('complainer@example.com')->send(new MailLogTestMailable);

    $entry = MailLogEntry::query()->sole();

    expect(msDelivered())->toBe([])
        ->and($entry->status)->toBe(MailLogStatus::Suppressed)
        ->and($entry->error)->not->toBeNull()
        ->and($entry->recipients()->pluck('recipient_hash')->all())->toBe([MailLogRecipient::hashAddress('complainer@example.com')]);
});

it('sends to the recipients that are not suppressed and drops the ones that are', function (): void {
    // Catches: one suppressed address blocking, or being sent, a message that has other recipients.
    msSuppress('complainer@example.com');

    Mail::to(['complainer@example.com', 'fine@example.com'])->cc('also-fine@example.com')->bcc('complainer@example.com')->send(new MailLogTestMailable);

    expect(msDelivered())->toEqualCanonicalizing(['fine@example.com', 'also-fine@example.com'])
        ->and(MailLogEntry::query()->sole()->recipient_count)->toBe(2);
});

it('sends to everyone while the suppression list is empty and once a recipient is released', function (): void {
    // Catches: a suppression that can never be undone by an administrator.
    $row = msSuppress('later@example.com');
    $row->forceFill(['released_at' => now()])->save();

    Mail::to('later@example.com')->send(new MailLogTestMailable);

    expect(msDelivered())->toBe(['later@example.com']);
});

it('keeps sign-in mail flowing to a recipient who complained but still stops it for a permanent bounce', function (): void {
    // Catches: a spam complaint about a newsletter locking someone out of password resets and sign-in codes.
    msSuppress('complainer@example.com', MailSuppressionReason::Complaint);
    msSuppress('dead@example.com', MailSuppressionReason::HardBounce);

    Mail::to('complainer@example.com')->send(new MailLogLoginCodeMailable);
    Mail::to('dead@example.com')->send(new MailLogLoginCodeMailable);

    expect(msDelivered())->toBe(['complainer@example.com']);
});

it('sends the link that confirms an address to a person who complained about other mail', function (): void {
    msSuppress('complainer@example.com', MailSuppressionReason::Complaint);

    Notification::route('mail', 'complainer@example.com')->notify(new ConfirmAddressNotification('https://example.com/confirm'));

    expect(msDelivered())->toBe(['complainer@example.com']);
});

it('asks every suppression list another package has tagged, without that package being installed here', function (): void {
    // Catches: the shared contract only ever consulting Mail Log's own table, so Email Studio's list is never honoured.
    app()->bind('test.foreign-list', static fn (): RecipientSuppressionList => new class implements RecipientSuppressionList
    {
        public function isSuppressed(string $address, bool $includeComplaints = true): bool
        {
            return $address === 'unsubscribed@example.com';
        }
    });
    app()->tag(['test.foreign-list'], RecipientSuppressionList::TAG);
    app()->forgetInstance(RecipientSuppressionList::class);

    Mail::to(['unsubscribed@example.com', 'fine@example.com'])->send(new MailLogTestMailable);

    expect(msDelivered())->toBe(['fine@example.com']);
});

it('sends the message when the suppression check itself fails', function (): void {
    // Catches: a broken suppression table stopping every email the site sends.
    app()->instance(RecipientSuppressionList::class, new class implements RecipientSuppressionList
    {
        public function isSuppressed(string $address, bool $includeComplaints = true): bool
        {
            throw new RuntimeException('database is down');
        }
    });

    Mail::to('fine@example.com')->send(new MailLogTestMailable);

    expect(msDelivered())->toBe(['fine@example.com']);
});

it('tells Postmark and Mailgun not to track unless the source is switched on and is not security mail', function (): void {
    // Catches: the provider account's own tracking defaults recording opens for sources nobody switched on.
    config()->set('mail.mailers.pm', ['transport' => 'postmark']);
    config()->set('mail.mailers.mg', ['transport' => 'mailgun']);

    $headers = static function (string $mailer, string $mailable): Headers {
        $message = (new Email)->to('a@example.com')->subject('s')->text('t');
        (new ApplyEngagementTrackingListener)->handle(new MessageSending($message, ['mailer' => $mailer, '__laravel_mailable' => $mailable]));

        return $message->getHeaders();
    };

    expect($headers('pm', 'App\\Mail\\Newsletter')->get('X-PM-TrackOpens')?->getBodyAsString())->toBe('false')
        ->and($headers('mg', 'App\\Mail\\Newsletter')->get('X-Mailgun-Track-Opens')?->getBodyAsString())->toBe('no');

    OutboundMessageSource::query()->create(['source_key' => 'mailable|App\\Mail\\Newsletter|mail', 'kind' => 'mailable', 'source_class' => 'App\\Mail\\Newsletter', 'channel' => 'mail', 'first_seen_at' => now(), 'track_engagement' => true]);
    OutboundMessageSource::query()->create(['source_key' => 'mailable|App\\Mail\\ResetPasswordMail|mail', 'kind' => 'mailable', 'source_class' => 'App\\Mail\\ResetPasswordMail', 'channel' => 'mail', 'first_seen_at' => now(), 'track_engagement' => true]);

    expect($headers('pm', 'App\\Mail\\Newsletter')->get('X-PM-TrackOpens')?->getBodyAsString())->toBe('true')
        ->and($headers('mg', 'App\\Mail\\Newsletter')->get('X-Mailgun-Track-Clicks')?->getBodyAsString())->toBe('yes')
        ->and($headers('pm', 'App\\Mail\\ResetPasswordMail')->get('X-PM-TrackOpens')?->getBodyAsString())->toBe('false');
});

it('refuses to switch engagement on for sign-in mail and lets the permitted administrator switch other sources', function (): void {
    // Catches: the admin switch or its action turning tracking on for password resets, or any administrator changing what is recorded.
    $newsletter = OutboundMessageSource::query()->create(['source_key' => 'mailable|App\\Mail\\Newsletter|mail', 'kind' => 'mailable', 'source_class' => 'App\\Mail\\Newsletter', 'channel' => 'mail', 'first_seen_at' => now()]);
    $reset = OutboundMessageSource::query()->create(['source_key' => 'notification|Illuminate\\Auth\\Notifications\\ResetPassword|mail', 'kind' => 'notification', 'source_class' => ResetPassword::class, 'channel' => 'mail', 'first_seen_at' => now()]);

    expect(SetOutboundMessageSourceEngagementAction::run($newsletter, true)->track_engagement)->toBeTrue()
        ->and(SetOutboundMessageSourceEngagementAction::run($newsletter, false)->track_engagement)->toBeFalse()
        ->and(fn () => SetOutboundMessageSourceEngagementAction::run($reset, true))->toThrow(RuntimeException::class)
        ->and($reset->refresh()->track_engagement)->toBeFalse();

    $user = test()->createUser();
    $admin = test()->createUserWithRole('super_admin');

    if (! $user instanceof AuthUser || ! $admin instanceof AuthUser) {
        throw new UnexpectedValueException('Expected test users.');
    }

    $policy = new OutboundMessageSourcePolicy;

    expect($policy->manageEngagement($user, $newsletter))->toBeFalse()
        ->and($policy->manageEngagement($admin, $reset))->toBeFalse();
});

it('lists complaints by message and by day with the recipient only as a shortened hash', function (): void {
    // Catches: the complaints view showing a readable address, or listing messages nobody complained about.
    test()->actingAsAdmin();
    $complained = MailLogEntry::query()->create(['uuid' => (string) Str::uuid(), 'status' => MailLogStatus::Complained, 'complained_at' => now()->subDays(2), 'mailer' => 'resend', 'source_key' => 'mailable|App\\Mail\\Newsletter|mail', 'mailable_class' => 'App\\Mail\\Newsletter']);
    $complained->recipients()->create(['kind' => MailLogRecipientKind::To, 'recipient_hash' => (string) MailLogRecipient::hashAddress('complainer@example.com')]);
    $old = MailLogEntry::query()->create(['uuid' => (string) Str::uuid(), 'status' => MailLogStatus::Complained, 'complained_at' => now()->subDays(200), 'mailer' => 'resend']);
    $clean = MailLogEntry::query()->create(['uuid' => (string) Str::uuid(), 'status' => MailLogStatus::Delivered, 'mailer' => 'resend']);
    $hash = (string) MailLogRecipient::hashAddress('complainer@example.com');

    expect(SpamComplaintsPage::getCluster())->toBe(MailLogCluster::class);

    Livewire::test(SpamComplaintsPage::class)
        ->assertCanSeeTableRecords([$complained])
        ->assertCanNotSeeTableRecords([$old, $clean])
        ->assertSee(mb_substr($hash, 0, 12))
        ->assertDontSee($hash)
        ->assertDontSee('complainer@example.com');
});

it('needs permission to open the complaints page', function (): void {
    // Catches: any signed-in admin reading who complained.
    test()->actingAsUser();

    expect(SpamComplaintsPage::canAccess())->toBeFalse();
});

it('lets an administrator allow mail to an address again after it bounced', function (): void {
    // Catches: a bounced address that nobody can take off the list, so its owner never gets a password reset again.
    test()->actingAsAdmin();
    msSuppress('back@example.com', MailSuppressionReason::HardBounce);
    msSuppress('other@example.com', MailSuppressionReason::HardBounce);
    Mail::to('back@example.com')->send(new MailLogLoginCodeMailable);

    $page = Livewire::test(ViewMailLogEntry::class, ['record' => MailLogEntry::query()->sole()->getKey()])
        ->assertActionVisible('sendAgainToAddress')
        ->callAction('sendAgainToAddress')
        ->assertHasNoActionErrors();

    Mail::to('back@example.com')->send(new MailLogLoginCodeMailable);
    Mail::to('other@example.com')->send(new MailLogLoginCodeMailable);

    expect(msDelivered())->toBe(['back@example.com']);
    $page->assertActionHidden('sendAgainToAddress');

    $lifted = MailSuppression::query()->where('recipient_hash', MailLogRecipient::hashAddress('back@example.com'))->sole();
    expect($lifted->released_by)->toBe(auth()->id())
        ->and(MailSuppression::query()->whereNull('released_at')->sole()->released_by)->toBeNull();
});
