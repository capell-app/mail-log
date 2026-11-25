<?php

declare(strict_types=1);

namespace Capell\MailLog\Filament\Resources\OutboundMessageSources\Pages;

use Capell\MailLog\Filament\Resources\OutboundMessageSources\OutboundMessageSourceResource;
use Filament\Resources\Pages\ListRecords;
use Override;

final class ListOutboundMessageSources extends ListRecords
{
    /** @return class-string<OutboundMessageSourceResource> */
    #[Override]
    public static function getResource(): string
    {
        return OutboundMessageSourceResource::class;
    }

    #[Override]
    public function getSubheading(): string
    {
        return (string) __('capell-mail-log::package.catalogue.subheading');
    }

    /**
     * @return array<int, mixed>
     */
    #[Override]
    protected function getHeaderActions(): array
    {
        return [];
    }
}
