<?php

declare(strict_types=1);

use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Support\Extensions\ExtensionManagementSurfaceRegistry;
use Capell\MailLog\Filament\Clusters\MailLogCluster;
use Capell\MailLog\Filament\Pages\SpamComplaintsPage;
use Capell\MailLog\Filament\Resources\MailLogEntries\MailLogEntryResource;
use Capell\MailLog\Filament\Resources\OutboundHeldMessages\OutboundHeldMessageResource;
use Capell\MailLog\Filament\Resources\OutboundMessageSources\OutboundMessageSourceResource;

it('shows mail log as one Developer sidebar item with its four screens inside the cluster', function (): void {
    expect(MailLogCluster::getNavigationGroup())->toBe(NavigationGroupEnum::Developer)
        ->and(MailLogCluster::getNavigationLabel())->toBe('Mail log')
        ->and(MailLogEntryResource::getCluster())->toBe(MailLogCluster::class)
        ->and(OutboundMessageSourceResource::getCluster())->toBe(MailLogCluster::class)
        ->and(OutboundHeldMessageResource::getCluster())->toBe(MailLogCluster::class)
        ->and(SpamComplaintsPage::getCluster())->toBe(MailLogCluster::class)
        ->and(MailLogEntryResource::getNavigationGroup())->toBeNull();
});

it('keeps the clustered mail log screens at their existing admin addresses', function (): void {
    // The cluster adds its own slug in front, so screen slugs leave the package prefix out.
    expect(MailLogCluster::getSlug() . '/' . MailLogEntryResource::getSlug())->toBe('mail-log/messages')
        ->and(MailLogCluster::getSlug() . '/' . OutboundMessageSourceResource::getSlug())->toBe('mail-log/catalogue')
        ->and(MailLogCluster::getSlug() . '/' . OutboundHeldMessageResource::getSlug())->toBe('mail-log/held')
        ->and(MailLogCluster::getSlug() . '/' . SpamComplaintsPage::getSlug())->toBe('mail-log/spam-complaints');
});

it('labels the Extensions page settings link "Mail log", not the first screen\'s name', function (): void {
    $labels = array_map(
        static fn ($surface): string => (string) __($surface->label),
        resolve(ExtensionManagementSurfaceRegistry::class)->surfacesForPackage('capell-app/mail-log'),
    );

    expect($labels)->toContain('Mail log')->not->toContain('Sent mail');
});
