<?php

declare(strict_types=1);

namespace Capell\MailLog\Filament\Resources\MailLogEntries\Tables;

use Capell\MailLog\Enums\MailLogStatus;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\MailLogRecipient;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class MailLogEntriesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('status')
                    ->label(__('capell-mail-log::package.fields.status'))
                    ->badge(),
                TextColumn::make('subject')
                    ->label(__('capell-mail-log::package.fields.subject'))
                    ->placeholder(__('capell-mail-log::package.fields.no_subject'))
                    ->limit(60)
                    ->searchable(),
                TextColumn::make('source_class')
                    ->label(__('capell-mail-log::package.fields.source_class'))
                    ->state(static fn (MailLogEntry $record): ?string => $record->sourceClass() === null ? null : class_basename($record->sourceClass()))
                    ->tooltip(static fn (MailLogEntry $record): ?string => $record->sourceClass())
                    ->placeholder(__('capell-mail-log::package.fields.unknown')),
                TextColumn::make('mailer')
                    ->label(__('capell-mail-log::package.fields.mailer'))
                    ->placeholder(__('capell-mail-log::package.fields.unknown'))
                    ->toggleable(),
                TextColumn::make('delivered_mailer')
                    ->label(__('capell-mail-log::package.fields.delivered_mailer'))
                    ->badge()
                    ->color(static fn (MailLogEntry $record): string => $record->fallback_from === null ? 'gray' : 'warning')
                    ->tooltip(static fn (MailLogEntry $record): ?string => $record->fallback_from === null ? null : $record->fallback_reason)
                    ->placeholder(__('capell-mail-log::package.fields.not_yet'))
                    ->toggleable(),
                TextColumn::make('recipient_count')
                    ->label(__('capell-mail-log::package.fields.recipient_count'))
                    ->numeric()
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label(__('capell-mail-log::package.fields.created_at'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('error')
                    ->label(__('capell-mail-log::package.fields.error'))
                    ->limit(50)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->searchable()
            ->filters([
                SelectFilter::make('status')
                    ->label(__('capell-mail-log::package.filters.status'))
                    ->options(MailLogStatus::class)
                    ->multiple(),
                SelectFilter::make('mailer')
                    ->label(__('capell-mail-log::package.filters.mailer'))
                    ->options(static fn (): array => self::distinctOptions('mailer')),
                TernaryFilter::make('used_fallback')
                    ->label(__('capell-mail-log::package.filters.used_fallback'))
                    ->nullable()
                    ->attribute('fallback_from'),
                SelectFilter::make('source_class')
                    ->label(__('capell-mail-log::package.filters.source_class'))
                    ->options(static fn (): array => [
                        ...self::distinctOptions('notification_class'),
                        ...self::distinctOptions('mailable_class'),
                    ])
                    ->query(static function (Builder $query, array $data): Builder {
                        $class = $data['value'] ?? null;

                        return is_string($class) && $class !== ''
                            ? $query->where(static fn (Builder $query): Builder => $query->where('notification_class', $class)->orWhere('mailable_class', $class))
                            : $query;
                    }),
                Filter::make('recipient')
                    ->label(__('capell-mail-log::package.filters.recipient'))
                    ->schema([
                        TextInput::make('address')
                            ->label(__('capell-mail-log::package.filters.recipient'))
                            ->helperText(__('capell-mail-log::package.filters.recipient_helper'))
                            ->email(),
                    ])
                    ->query(static function (Builder $query, array $data): Builder {
                        $hash = MailLogRecipient::hashAddress($data['address'] ?? null);

                        return $hash === null
                            ? $query
                            : $query->whereHas('recipients', static fn (Builder $query): Builder => $query->where('recipient_hash', $hash));
                    }),
                Filter::make('created_at')
                    ->label(__('capell-mail-log::package.filters.created_at'))
                    ->schema([
                        DatePicker::make('from')
                            ->label(__('capell-mail-log::package.filters.from')),
                        DatePicker::make('until')
                            ->label(__('capell-mail-log::package.filters.until')),
                    ])
                    ->query(static function (Builder $query, array $data): Builder {
                        $from = $data['from'] ?? null;
                        $until = $data['until'] ?? null;

                        return $query
                            ->when(is_string($from) && $from !== '', static fn (Builder $query): Builder => $query->whereDate('created_at', '>=', $from))
                            ->when(is_string($until) && $until !== '', static fn (Builder $query): Builder => $query->whereDate('created_at', '<=', $until));
                    }),
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->emptyStateHeading(__('capell-mail-log::package.empty.heading'))
            ->emptyStateDescription(__('capell-mail-log::package.empty.description'))
            ->emptyStateIcon('heroicon-o-envelope');
    }

    /**
     * @return array<string, string>
     */
    private static function distinctOptions(string $column): array
    {
        return MailLogEntry::query()
            ->whereNotNull($column)
            ->distinct()
            ->orderBy($column)
            ->limit(200)
            ->pluck($column)
            ->filter(static fn (mixed $value): bool => is_string($value) && $value !== '')
            ->mapWithKeys(static fn (string $value): array => [$value => str_contains($value, '\\') ? class_basename($value) : $value])
            ->all();
    }
}
