<?php

declare(strict_types=1);

namespace Capell\MailLog\Filament\Pages;

use BackedEnum;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Core\Facades\CapellCore;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Providers\MailLogServiceProvider;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Count;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Override;

/**
 * Messages recipients marked as spam, grouped by the message that caused them and by day, so an
 * email that starts drawing complaints stands out. Recipients appear only as the keyed hash the
 * log already holds, shortened; an address is never shown or stored.
 */
final class SpamComplaintsPage extends Page implements HasActions, HasTable
{
    use InteractsWithActions;
    use InteractsWithTable;

    protected static ?string $slug = 'mail-log/spam-complaints';

    protected static BackedEnum|string|null $navigationIcon = Heroicon::OutlinedExclamationTriangle;

    protected static ?int $navigationSort = 62;

    #[Override]
    public static function canAccess(): bool
    {
        return CapellCore::isPackageInstalled(MailLogServiceProvider::$packageName) && Gate::allows('viewAny', MailLogEntry::class);
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-mail-log::package.complaints.navigation');
    }

    #[Override]
    public static function getNavigationGroup(): NavigationGroupEnum
    {
        return NavigationGroupEnum::Developer;
    }

    #[Override]
    public function getTitle(): string
    {
        return (string) __('capell-mail-log::package.complaints.title');
    }

    #[Override]
    public function getSubheading(): string
    {
        return (string) __('capell-mail-log::package.complaints.subheading');
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(MailLogEntry::query()->whereNotNull('complained_at')->with('recipients'))
            ->defaultSort('complained_at', 'desc')
            ->groups([
                Group::make('source_key')
                    ->label(__('capell-mail-log::package.complaints.by_source'))
                    ->getTitleFromRecordUsing(static fn (MailLogEntry $record): string => $record->sourceClass() === null ? (string) __('capell-mail-log::package.fields.unknown') : class_basename($record->sourceClass())),
                Group::make('complained_at')
                    ->label(__('capell-mail-log::package.complaints.by_day'))
                    ->date(),
            ])
            ->defaultGroup('source_key')
            ->columns([
                TextColumn::make('complained_at')
                    ->label(__('capell-mail-log::package.complaints.fields.complained_at'))
                    ->dateTime()
                    ->sortable()
                    ->summarize(Count::make()->label(__('capell-mail-log::package.complaints.total'))),
                TextColumn::make('source_class')
                    ->label(__('capell-mail-log::package.fields.source_class'))
                    ->state(static fn (MailLogEntry $record): ?string => $record->sourceClass() === null ? null : class_basename($record->sourceClass()))
                    ->tooltip(static fn (MailLogEntry $record): ?string => $record->sourceClass())
                    ->placeholder(__('capell-mail-log::package.fields.unknown')),
                TextColumn::make('recipients.recipient_hash')
                    ->label(__('capell-mail-log::package.complaints.fields.recipient'))
                    ->formatStateUsing(static fn (string $state): string => mb_substr($state, 0, 12) . '…')
                    ->listWithLineBreaks(),
                TextColumn::make('mailer')
                    ->label(__('capell-mail-log::package.fields.mailer'))
                    ->placeholder(__('capell-mail-log::package.fields.unknown')),
            ])
            ->filters([
                SelectFilter::make('period')
                    ->label(__('capell-mail-log::package.complaints.period'))
                    ->options([
                        '7' => (string) __('capell-mail-log::package.complaints.periods.week'),
                        '30' => (string) __('capell-mail-log::package.complaints.periods.month'),
                        '90' => (string) __('capell-mail-log::package.complaints.periods.quarter'),
                        '365' => (string) __('capell-mail-log::package.complaints.periods.year'),
                    ])
                    ->default('30')
                    ->selectablePlaceholder(false)
                    ->query(static fn (Builder $query, array $data): Builder => $query->where('complained_at', '>=', now()->subDays(max(1, (int) ($data['value'] ?? 30))))),
            ])
            ->emptyStateHeading(__('capell-mail-log::package.complaints.empty.heading'))
            ->emptyStateDescription(__('capell-mail-log::package.complaints.empty.description'));
    }
}
