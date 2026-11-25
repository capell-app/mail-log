<?php

declare(strict_types=1);

namespace Capell\MailLog\Filament\Resources\MailLogEntries\Pages;

use Capell\MailLog\Filament\Resources\MailLogEntries\MailLogEntryResource;
use Capell\MailLog\Models\MailLogEntry;
use Filament\Resources\Pages\ViewRecord;
use Override;

/**
 * @property-read MailLogEntry $record
 */
final class ViewMailLogEntry extends ViewRecord
{
    /** @return class-string<MailLogEntryResource> */
    #[Override]
    public static function getResource(): string
    {
        return MailLogEntryResource::class;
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
