<?php

declare(strict_types=1);

namespace Capell\MailLog\Filament\Resources\MailLogEntries\Pages;

use Capell\MailLog\Filament\Resources\MailLogEntries\MailLogEntryResource;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\OutboundHeldMessage;
use Capell\MailLog\Support\MailLogSuppressionList;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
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
        return [
            Action::make('sendAgainToAddress')
                ->label(__('capell-mail-log::package.suppression.release'))
                ->icon(Heroicon::OutlinedEnvelopeOpen)
                ->color('gray')
                ->visible(fn (): bool => Gate::allows('manage', OutboundHeldMessage::class) && resolve(MailLogSuppressionList::class)->holdsBack($this->record))
                ->requiresConfirmation()
                ->modalDescription(__('capell-mail-log::package.suppression.release_confirm'))
                ->action(function (): void {
                    Gate::authorize('manage', OutboundHeldMessage::class);

                    $by = auth()->id();
                    resolve(MailLogSuppressionList::class)->releaseFor($this->record, is_numeric($by) ? (int) $by : null);

                    Notification::make()
                        ->title(__('capell-mail-log::package.suppression.released'))
                        ->success()
                        ->send();
                }),
        ];
    }
}
