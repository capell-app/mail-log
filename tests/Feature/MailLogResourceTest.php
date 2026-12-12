<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\MailLog\Enums\MailLogRecipientKind;
use Capell\MailLog\Enums\MailLogStatus;
use Capell\MailLog\Filament\Clusters\MailLogCluster;
use Capell\MailLog\Filament\Resources\MailLogEntries\MailLogEntryResource;
use Capell\MailLog\Filament\Resources\MailLogEntries\Pages\ListMailLogEntries;
use Capell\MailLog\Filament\Resources\MailLogEntries\Pages\ViewMailLogEntry;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\MailLogRecipient;
use Capell\MailLog\Tests\Fixtures\MailLogTestMailable;
use Capell\MailLog\Tests\Fixtures\MailLogTestNotification;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

function mailLogPermission(string $affix): string
{
    $permissions = Utils::getConfig()->permissions;

    return FilamentShield::defaultPermissionKeyBuilder(
        affix: $affix,
        separator: $permissions->separator,
        subject: 'MailLogEntry',
        case: $permissions->case,
    );
}

function actingAsMailLogViewer(): void
{
    test()->actingAsAdmin();
}

/**
 * @param  array<string, mixed>  $attributes
 */
function mailLogRow(array $attributes = [], ?string $recipient = null): MailLogEntry
{
    $entry = MailLogEntry::query()->create([
        'uuid' => (string) Str::uuid(),
        'status' => MailLogStatus::Sent,
        'subject' => 'Row',
        'mailer' => 'postmark',
        ...$attributes,
    ]);

    if ($recipient !== null) {
        $entry->recipients()->create(['kind' => MailLogRecipientKind::To, 'recipient_hash' => (string) MailLogRecipient::hashAddress($recipient)]);
        $entry->forceFill(['recipient_count' => 1])->save();
    }

    return $entry;
}

it('needs global administration and the mail log permission to list or open rows', function (): void {
    // Catches: any signed-in admin user, or a site-scoped user holding the permission, reading every email the site has sent.
    Permission::findOrCreate(mailLogPermission('view_any'));
    $entry = mailLogRow();

    test()->actingAsUser();

    expect(MailLogEntryResource::canViewAny())->toBeFalse()
        ->and(MailLogEntryResource::canView($entry))->toBeFalse();

    test()->actingAs(test()->createUserWithPermission(mailLogPermission('view_any')));

    expect(MailLogEntryResource::canViewAny())->toBeFalse()
        ->and(MailLogEntryResource::canView($entry))->toBeFalse();

    actingAsMailLogViewer();

    expect(MailLogEntryResource::canViewAny())->toBeTrue()
        ->and(MailLogEntryResource::canView($entry))->toBeTrue();
});

it('is read-only for everyone, including administrators', function (): void {
    // Catches: an edit or delete action letting staff alter the evidence.
    test()->actingAsAdmin();
    $entry = mailLogRow();

    expect(MailLogEntryResource::canCreate())->toBeFalse()
        ->and(MailLogEntryResource::canEdit($entry))->toBeFalse()
        ->and(MailLogEntryResource::canDelete($entry))->toBeFalse()
        ->and(MailLogEntryResource::canDeleteAny())->toBeFalse()
        ->and(array_keys(MailLogEntryResource::getPages()))->toBe(['index', 'view']);
});

it('lists rows and filters them by status, mailer, sending class, recipient and date', function (): void {
    // Catches: a filter that does not narrow the list, which defeats tracing one missing email.
    actingAsMailLogViewer();

    $delivered = mailLogRow(['status' => MailLogStatus::Delivered, 'notification_class' => MailLogTestNotification::class, 'subject' => 'Security alert'], 'person@example.com');
    $failed = mailLogRow(['status' => MailLogStatus::Failed, 'mailer' => 'smtp', 'mailable_class' => MailLogTestMailable::class, 'error' => 'Connection refused']);
    $old = mailLogRow(['subject' => 'Old']);
    $old->forceFill(['created_at' => now()->subDays(10)])->save();

    Livewire::test(ListMailLogEntries::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$delivered, $failed, $old])
        ->filterTable('status', [MailLogStatus::Failed->value])
        ->assertCanSeeTableRecords([$failed])
        ->assertCanNotSeeTableRecords([$delivered, $old]);

    Livewire::test(ListMailLogEntries::class)
        ->filterTable('mailer', 'smtp')
        ->assertCanSeeTableRecords([$failed])
        ->assertCanNotSeeTableRecords([$delivered, $old]);

    Livewire::test(ListMailLogEntries::class)
        ->filterTable('source_class', MailLogTestNotification::class)
        ->assertCanSeeTableRecords([$delivered])
        ->assertCanNotSeeTableRecords([$failed, $old]);

    Livewire::test(ListMailLogEntries::class)
        ->filterTable('recipient', ['address' => 'PERSON@example.com'])
        ->assertCanSeeTableRecords([$delivered])
        ->assertCanNotSeeTableRecords([$failed, $old]);

    Livewire::test(ListMailLogEntries::class)
        ->filterTable('created_at', ['from' => now()->subDays(11)->toDateString(), 'until' => now()->subDays(9)->toDateString()])
        ->assertCanSeeTableRecords([$old])
        ->assertCanNotSeeTableRecords([$delivered, $failed]);
});

it('shows one message with its timeline and reason but no recipient address', function (): void {
    // Catches: the detail page failing to render, or exposing anything beyond the stored record.
    actingAsMailLogViewer();
    $entry = mailLogRow(['status' => MailLogStatus::Bounced, 'subject' => 'Password reset', 'error' => 'HardBounce — mailbox not found', 'bounced_at' => now()], 'person@example.com');

    Livewire::test(ViewMailLogEntry::class, ['record' => $entry->getRouteKey()])
        ->assertSuccessful()
        ->assertSee('Password reset')
        ->assertSee('HardBounce — mailbox not found')
        ->assertSee(__('capell-mail-log::package.status.bounced'))
        ->assertDontSee('person@example.com')
        ->assertDontSee((string) MailLogRecipient::hashAddress('person@example.com'));
});

it('sits under the developer navigation group with translated labels', function (): void {
    // Catches: untranslated or misplaced navigation.
    expect(MailLogEntryResource::getNavigationLabel())->toBe('Sent mail')
        ->and(MailLogEntryResource::getCluster())->toBe(MailLogCluster::class)
        ->and(MailLogCluster::getNavigationGroup())->toBe(NavigationGroupEnum::Developer)
        ->and(MailLogEntryResource::getModelLabel())->toBe('Logged email')
        ->and(MailLogEntryResource::getPluralModelLabel())->toBe('Sent mail')
        // Catches: the breadcrumb reading "Mail log, Mail log, List" because the cluster and its first screen shared a name.
        ->and(MailLogEntryResource::getPluralModelLabel())->not->toBe(MailLogCluster::getClusterBreadcrumb())
        // Catches: the heading and breadcrumb reading "Sent Mail" because Filament title-cases the plural label.
        ->and(MailLogEntryResource::getTitleCasePluralModelLabel())->toBe('Sent mail');
});

it('splits the mail log into failed, bounced and marked as spam tabs with badges', function (): void {
    // Catches: a tab filtering on the wrong status, or a badge counting rows the tab does not show.
    actingAsMailLogViewer();

    $failed = mailLogRow(['status' => MailLogStatus::Failed, 'subject' => 'Failed row']);
    $bounced = mailLogRow(['status' => MailLogStatus::Bounced, 'subject' => 'Bounced row']);
    $complained = mailLogRow(['status' => MailLogStatus::Complained, 'subject' => 'Complained row']);
    $delivered = mailLogRow(['status' => MailLogStatus::Delivered, 'subject' => 'Delivered row']);

    $list = Livewire::test(ListMailLogEntries::class)
        ->assertSeeText([
            __('capell-mail-log::package.tabs.all'),
            __('capell-mail-log::package.status.failed'),
            __('capell-mail-log::package.status.bounced'),
            __('capell-mail-log::package.status.complained'),
        ]);

    $page = $list->instance();

    throw_unless($page instanceof ListMailLogEntries, LogicException::class);

    $tabs = $page->getCachedTabs();
    expect($tabs['failed']->getBadge())->toEqual(1)
        ->and($tabs['bounced']->getBadge())->toEqual(1)
        ->and($tabs['complained']->getBadge())->toEqual(1);

    $list->set('activeTab', 'failed')
        ->assertCanSeeTableRecords([$failed])
        ->assertCanNotSeeTableRecords([$bounced, $complained, $delivered]);

    $list->set('activeTab', 'bounced')
        ->assertCanSeeTableRecords([$bounced])
        ->assertCanNotSeeTableRecords([$failed, $complained, $delivered]);

    $list->set('activeTab', 'complained')
        ->assertCanSeeTableRecords([$complained])
        ->assertCanNotSeeTableRecords([$failed, $bounced, $delivered]);

    $list->set('activeTab', 'all')
        ->assertCanSeeTableRecords([$failed, $bounced, $complained, $delivered]);
});
