<?php

declare(strict_types=1);

use Capell\Core\Actions\Messaging\DiscoverOutboundMessageSourcesAction;
use Capell\Core\Data\Messaging\OutboundMessageSourceData;
use Capell\Core\Enums\Messaging\OutboundMessageKind;
use Capell\Core\Events\PackageInstalled;
use Capell\Core\Facades\CapellCore;
use Capell\MailLog\Actions\SyncOutboundMessageCatalogueAction;
use Capell\MailLog\Models\OutboundMessageSource;

/** @param  array<string, string>  $classes  message class => the package it is in */
function messagesInInstalledCode(array $classes): void
{
    DiscoverOutboundMessageSourcesAction::clearFake();
    DiscoverOutboundMessageSourcesAction::shouldRun()->andReturn(array_map(
        static fn (string $class, string $package): OutboundMessageSourceData => new OutboundMessageSourceData(OutboundMessageKind::Mailable, $class, 'mail', $package),
        array_keys($classes),
        $classes,
    ));
}

/** @return list<string> */
function listedMessages(): array
{
    return array_values(OutboundMessageSource::query()->orderBy('source_class')->get()
        ->map(static fn (OutboundMessageSource $source): string => (string) $source->source_class)
        ->all());
}

beforeEach(function (): void {
    CapellCore::forcePackageInstalled('acme/bookings');
    CapellCore::forcePackageInstalled('acme/orders');
    messagesInInstalledCode(['Acme\Orders\OrderPlaced' => 'acme/orders', 'App\Mail\Welcome' => 'app']);
    SyncOutboundMessageCatalogueAction::run();
});

it('lists the messages of a package that is installed later', function (): void {
    // Catches: a catalogue that is only read once, so a new package's messages are missing.
    messagesInInstalledCode(['Acme\Bookings\BookingMade' => 'acme/bookings', 'Acme\Orders\OrderPlaced' => 'acme/orders', 'App\Mail\Welcome' => 'app']);
    event(new PackageInstalled(CapellCore::getPackage('acme/bookings')));

    expect(listedMessages())->toBe(['Acme\Bookings\BookingMade', 'Acme\Orders\OrderPlaced', 'App\Mail\Welcome']);
});

it('drops the messages of a removed package that were never sent, and keeps the ones the log refers to', function (): void {
    // Catches: messages of a package that is long gone listed as something the site can send.
    messagesInInstalledCode(['Acme\Orders\OrderPlaced' => 'acme/orders', 'Acme\Orders\OrderShipped' => 'acme/orders', 'App\Mail\Welcome' => 'app']);
    SyncOutboundMessageCatalogueAction::run();
    OutboundMessageSource::query()->where('source_class', 'Acme\Orders\OrderShipped')->update(['send_count' => 1, 'last_sent_at' => now()]);

    CapellCore::markPackageUninstalled('acme/orders');
    messagesInInstalledCode(['App\Mail\Welcome' => 'app']);
    SyncOutboundMessageCatalogueAction::run();

    expect(listedMessages())->toBe(['Acme\Orders\OrderShipped', 'App\Mail\Welcome']);
});

it('keeps the messages of a package that is only switched off', function (): void {
    // Catches: switching a package off and on losing who reviewed its messages, and announcing them as new again.
    CapellCore::markPackageInstalled('acme/orders');
    CapellCore::markPackageDisabled('acme/orders');
    expect(CapellCore::isPackageInstalled('acme/orders'))->toBeFalse();
    messagesInInstalledCode(['App\Mail\Welcome' => 'app']);
    SyncOutboundMessageCatalogueAction::run();

    expect(listedMessages())->toBe(['Acme\Orders\OrderPlaced', 'App\Mail\Welcome']);
});
