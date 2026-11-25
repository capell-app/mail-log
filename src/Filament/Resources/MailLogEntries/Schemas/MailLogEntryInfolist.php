<?php

declare(strict_types=1);

namespace Capell\MailLog\Filament\Resources\MailLogEntries\Schemas;

use Capell\MailLog\Models\MailLogEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * One message's record. Recipients appear only as a count: the log holds keyed hashes, never
 * addresses, so there is nothing readable to show.
 */
final class MailLogEntryInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('capell-mail-log::package.sections.message'))
                ->columns(2)
                ->schema([
                    TextEntry::make('status')
                        ->label(__('capell-mail-log::package.fields.status'))
                        ->badge(),
                    TextEntry::make('subject')
                        ->label(__('capell-mail-log::package.fields.subject'))
                        ->placeholder(__('capell-mail-log::package.fields.no_subject')),
                    TextEntry::make('notification_class')
                        ->label(__('capell-mail-log::package.fields.notification_class'))
                        ->placeholder(__('capell-mail-log::package.fields.not_applicable')),
                    TextEntry::make('mailable_class')
                        ->label(__('capell-mail-log::package.fields.mailable_class'))
                        ->placeholder(__('capell-mail-log::package.fields.not_applicable')),
                    TextEntry::make('mailer')
                        ->label(__('capell-mail-log::package.fields.mailer'))
                        ->placeholder(__('capell-mail-log::package.fields.unknown')),
                    TextEntry::make('delivered_mailer')
                        ->label(__('capell-mail-log::package.fields.delivered_mailer'))
                        ->placeholder(__('capell-mail-log::package.fields.not_yet')),
                    TextEntry::make('fallback_from')
                        ->label(__('capell-mail-log::package.fields.fallback_from'))
                        ->visible(static fn (?MailLogEntry $record): bool => $record?->fallback_from !== null),
                    TextEntry::make('fallback_reason')
                        ->label(__('capell-mail-log::package.fields.fallback_reason'))
                        ->visible(static fn (?MailLogEntry $record): bool => $record?->fallback_from !== null),
                    TextEntry::make('recipient_count')
                        ->label(__('capell-mail-log::package.fields.recipient_count'))
                        ->helperText(__('capell-mail-log::package.fields.recipient_count_helper')),
                    TextEntry::make('provider_message_id')
                        ->label(__('capell-mail-log::package.fields.provider_message_id'))
                        ->placeholder(__('capell-mail-log::package.fields.not_yet'))
                        ->copyable(),
                ]),
            Section::make(__('capell-mail-log::package.sections.timeline'))
                ->columns(3)
                ->schema([
                    ...array_map(
                        static fn (string $column): TextEntry => TextEntry::make($column)
                            ->label(__('capell-mail-log::package.fields.' . $column))
                            ->dateTime()
                            ->placeholder(__('capell-mail-log::package.fields.not_yet')),
                        ['created_at', 'sent_at', 'delivered_at', 'bounced_at', 'complained_at', 'failed_at'],
                    ),
                ]),
            Section::make(__('capell-mail-log::package.sections.error'))
                ->visible(static fn (?MailLogEntry $record): bool => is_string($record?->error) && $record->error !== '')
                ->schema([
                    TextEntry::make('error')
                        ->hiddenLabel()
                        ->columnSpanFull(),
                ]),
        ]);
    }
}
