<?php

declare(strict_types=1);

namespace Capell\MailLog\Providers;

use Capell\Admin\Data\AdminSurfaceContributionData;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Core\Support\Packages\RegistersInstalledRuntime;
use Capell\MailLog\Filament\Pages\SpamComplaintsPage;
use Capell\MailLog\Filament\Resources\MailLogEntries\MailLogEntryResource;
use Capell\MailLog\Filament\Resources\OutboundHeldMessages\OutboundHeldMessageResource;
use Capell\MailLog\Filament\Resources\OutboundMessageSources\OutboundMessageSourceResource;
use Illuminate\Support\ServiceProvider;
use Override;

final class AdminServiceProvider extends ServiceProvider
{
    use RegistersInstalledRuntime;

    #[Override]
    public function register(): void
    {
        $this->registerInstalledRuntime(MailLogServiceProvider::$packageName, 'admin');
    }

    protected function bootInstalledRuntime(): void
    {
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::resource(
            class: MailLogEntryResource::class,
            group: 'MailLog',
        ));
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::resource(
            class: OutboundMessageSourceResource::class,
            group: 'MailLogCatalogue',
        ));
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::page(SpamComplaintsPage::class));
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::resource(
            class: OutboundHeldMessageResource::class,
            group: 'MailLogHeld',
        ));
    }
}
