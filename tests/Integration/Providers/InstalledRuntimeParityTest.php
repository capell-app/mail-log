<?php

declare(strict_types=1);

use Capell\Admin\Facades\CapellAdmin;
use Capell\Core\Actions\InstallPackageAction;
use Capell\Core\Actions\RuntimeRefresh\RefreshInstalledPackageRuntimeAction;
use Capell\Core\Data\Runtime\RuntimeRoleSelectionData;
use Capell\Core\Enums\RuntimeRole;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Runtime\RuntimeRoleResolver;
use Capell\MailLog\Filament\Resources\MailLogEntries\MailLogEntryResource;
use Capell\MailLog\Listeners\RecordSendingMailListener;
use Capell\MailLog\Providers\MailLogServiceProvider;
use Capell\Tests\Support\InstalledRuntimeParity;
use Capell\Tests\Support\InstalledRuntimeState;
use Capell\Tests\Support\InstalledRuntimeTestCase;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Mail\Events\MessageSending;

it('matches fresh installed boot after in-process installation and repeated refresh', function (): void {
    InstalledRuntimeParity::assertPackage('mail-log');
});

it('listens to mail and schedules the clean-up only once installed, and offers the resource only in authoring runtimes', function (RuntimeRole $role, bool $installed): void {
    // Catches: an uninstalled package still listening to mail, or a refresh registering the listeners and schedule twice.
    InstalledRuntimeState::run(static function () use ($role, $installed): void {
        $app = InstalledRuntimeTestCase::boot(
            InstalledRuntimeParity::manifest('mail-log'),
            $installed,
            static function (Application $app) use ($role): void {
                $app->instance(RuntimeRoleResolver::class, new RuntimeRoleResolver(
                    RuntimeRoleSelectionData::fromConfiguredValue($role->value),
                ));
            },
            sourceRoot: dirname(__DIR__, 3),
        );
        $schedule = $app->make(Schedule::class);
        $events = $app->make(Dispatcher::class);

        $pruneEvents = static fn (): array => array_values(array_filter(
            $schedule->events(),
            static fn (Event $event): bool => is_string($event->command) && str_contains($event->command, 'capell:mail-log-prune'),
        ));
        $sendingListeners = static function () use ($events): int {
            $listeners = $events->getRawListeners()[MessageSending::class] ?? [];

            return count(array_filter(
                is_array($listeners) ? $listeners : [$listeners],
                static fn (mixed $listener): bool => $listener === RecordSendingMailListener::class,
            ));
        };

        if (! $installed) {
            expect($pruneEvents())->toBeEmpty()
                ->and($sendingListeners())->toBe(0)
                ->and(CapellAdmin::getAdminSurfaceRegistry()->resources())->not->toContain(MailLogEntryResource::class);

            InstalledRuntimeTestCase::prepareLateInstallMigrations($app);
            InstallPackageAction::run(CapellCore::getPackage(MailLogServiceProvider::$packageName));
        }

        $assertInstalled = static function () use ($role, $pruneEvents, $sendingListeners): void {
            $scheduled = $pruneEvents();

            expect($scheduled)->toHaveCount(1)
                ->and($scheduled[0]->expression)->toBe('0 0 * * *')
                ->and($scheduled[0]->onOneServer)->toBeTrue()
                ->and($sendingListeners())->toBe(1);

            $resources = CapellAdmin::getAdminSurfaceRegistry()->resources();

            if ($role === RuntimeRole::Public) {
                expect($resources)->not->toContain(MailLogEntryResource::class);
            } else {
                expect($resources)->toContain(MailLogEntryResource::class);
            }
        };

        $assertInstalled();
        $package = CapellCore::getPackage(MailLogServiceProvider::$packageName);
        RefreshInstalledPackageRuntimeAction::run($package);
        RefreshInstalledPackageRuntimeAction::run($package);
        $assertInstalled();
    });
})->with(RuntimeRole::deploymentRoles())->with([
    'fresh installation' => true,
    'late installation' => false,
]);
