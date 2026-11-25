<?php

declare(strict_types=1);

namespace Capell\MailLog\Filament\Resources\MailLogEntries\Pages;

use Capell\MailLog\Filament\Resources\MailLogEntries\MailLogEntryResource;
use Filament\Resources\Pages\ListRecords;
use Override;

final class ListMailLogEntries extends ListRecords
{
    /** @return class-string<MailLogEntryResource> */
    #[Override]
    public static function getResource(): string
    {
        return MailLogEntryResource::class;
    }

    #[Override]
    public function getSubheading(): string
    {
        return (string) __('capell-mail-log::package.resource.subheading');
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
