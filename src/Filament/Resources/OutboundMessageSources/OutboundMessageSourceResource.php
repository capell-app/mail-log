<?php

declare(strict_types=1);

namespace Capell\MailLog\Filament\Resources\OutboundMessageSources;

use BackedEnum;
use Capell\Core\Facades\CapellCore;
use Capell\MailLog\Actions\MarkOutboundMessageSourceReviewedAction;
use Capell\MailLog\Actions\SetOutboundMessageSourceEngagementAction;
use Capell\MailLog\Actions\SetOutboundMessageSourceHealthThresholdsAction;
use Capell\MailLog\Enums\OutboundMessageHealthMetric;
use Capell\MailLog\Filament\Clusters\MailLogCluster;
use Capell\MailLog\Filament\Resources\OutboundMessageSources\Pages\ListOutboundMessageSources;
use Capell\MailLog\Models\OutboundMessageSource;
use Capell\MailLog\Providers\MailLogServiceProvider;
use Capell\MailLog\Support\Health\OutboundMessageHealthThresholds;
use Capell\MailLog\Support\Health\OutboundMessageHealthWindow;
use Capell\MailLog\Support\SecurityMessageSources;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;
use Override;

/**
 * Every kind of message the site can send, on every channel, including ones never sent yet.
 * Shows class names, channels, owning packages and counts only.
 */
final class OutboundMessageSourceResource extends Resource
{
    protected static ?string $cluster = MailLogCluster::class;

    protected static ?string $slug = 'catalogue';

    protected static ?string $model = OutboundMessageSource::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static bool $isGloballySearchable = false;

    protected static ?int $navigationSort = 61;

    #[Override]
    public static function form(Schema $schema): Schema
    {
        return $schema;
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('first_seen_at', 'desc')
            ->columns([
                TextColumn::make('status')
                    ->label(__('capell-mail-log::package.catalogue.fields.status'))
                    ->state(static fn (OutboundMessageSource $record): string => $record->isNew()
                        ? (string) __('capell-mail-log::package.catalogue.new')
                        : (string) __('capell-mail-log::package.catalogue.reviewed'))
                    ->badge()
                    ->color(static fn (OutboundMessageSource $record): string => $record->isNew() ? 'warning' : 'gray'),
                TextColumn::make('source_class')
                    ->label(__('capell-mail-log::package.catalogue.fields.source'))
                    ->formatStateUsing(static fn (?string $state): string => $state === null ? (string) __('capell-mail-log::package.catalogue.unattributed') : class_basename($state))
                    ->tooltip(static fn (OutboundMessageSource $record): ?string => $record->source_class)
                    ->placeholder(__('capell-mail-log::package.catalogue.unattributed'))
                    ->searchable(),
                TextColumn::make('kind')
                    ->label(__('capell-mail-log::package.catalogue.fields.kind'))
                    ->formatStateUsing(static fn (OutboundMessageSource $record): string => (string) __('capell-mail-log::package.catalogue.kinds.' . $record->kind->value))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('channel')
                    ->label(__('capell-mail-log::package.catalogue.fields.channel'))
                    ->placeholder(__('capell-mail-log::package.catalogue.channel_unknown')),
                TextColumn::make('owning_package')
                    ->label(__('capell-mail-log::package.catalogue.fields.package'))
                    ->placeholder(__('capell-mail-log::package.fields.unknown'))
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('send_count')
                    ->label(__('capell-mail-log::package.catalogue.fields.send_count'))
                    ->numeric()
                    ->sortable(),
                TextColumn::make('last_sent_at')
                    ->label(__('capell-mail-log::package.catalogue.fields.last_sent_at'))
                    ->dateTime()
                    ->placeholder(__('capell-mail-log::package.catalogue.never_sent'))
                    ->sortable(),
                TextColumn::make('first_seen_at')
                    ->label(__('capell-mail-log::package.catalogue.fields.first_seen_at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('track_engagement')
                    ->label(__('capell-mail-log::package.catalogue.engagement.column'))
                    ->state(static fn (OutboundMessageSource $record): string => SecurityMessageSources::isSecurity($record->source_class)
                        ? (string) __('capell-mail-log::package.catalogue.engagement.never')
                        : (string) ($record->track_engagement ? __('capell-mail-log::package.catalogue.engagement.on') : __('capell-mail-log::package.catalogue.engagement.off')))
                    ->badge()
                    ->color(static fn (OutboundMessageSource $record): string => $record->recordsEngagement() ? 'info' : 'gray')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('health')
                    ->label(__('capell-mail-log::package.source_health.columns.health'))
                    ->state(static fn (OutboundMessageSource $record): string => (string) __('capell-mail-log::package.source_health.state.' . ($record->health_incidents === null || $record->health_incidents === [] ? 'healthy' : 'alerting')))
                    ->badge()
                    ->color(static fn (OutboundMessageSource $record): string => $record->health_incidents === null || $record->health_incidents === [] ? 'success' : 'danger')
                    ->tooltip(static fn (OutboundMessageSource $record): ?string => $record->health_incidents === null || $record->health_incidents === []
                        ? null
                        : implode(', ', array_filter(array_map(static fn (string $metric): ?string => OutboundMessageHealthMetric::tryFrom($metric)?->label(), array_keys($record->health_incidents))))),
                TextColumn::make('window_sent')
                    ->label(__('capell-mail-log::package.source_health.columns.sent'))
                    ->state(static fn (OutboundMessageSource $record): int => resolve(OutboundMessageHealthWindow::class)->for($record->source_key)->sent)
                    ->numeric()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('window_failed')
                    ->label(__('capell-mail-log::package.source_health.columns.failed'))
                    ->state(static fn (OutboundMessageSource $record): int => resolve(OutboundMessageHealthWindow::class)->for($record->source_key)->failed)
                    ->numeric()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('window_bounced')
                    ->label(__('capell-mail-log::package.source_health.columns.bounced'))
                    ->state(static function (OutboundMessageSource $record): string {
                        $health = resolve(OutboundMessageHealthWindow::class)->for($record->source_key);

                        return $health->bounced . ' (' . $health->bounceRate() . '%)';
                    }),
                TextColumn::make('window_complained')
                    ->label(__('capell-mail-log::package.source_health.columns.complained'))
                    ->state(static function (OutboundMessageSource $record): string {
                        $health = resolve(OutboundMessageHealthWindow::class)->for($record->source_key);

                        return $health->complained . ' (' . $health->complaintRate() . '%)';
                    }),
                TextColumn::make('window_fell_back')
                    ->label(__('capell-mail-log::package.source_health.columns.fell_back'))
                    ->state(static fn (OutboundMessageSource $record): int => resolve(OutboundMessageHealthWindow::class)->for($record->source_key)->fellBack)
                    ->numeric()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('window_held')
                    ->label(__('capell-mail-log::package.source_health.columns.held'))
                    ->state(static fn (OutboundMessageSource $record): int => resolve(OutboundMessageHealthWindow::class)->for($record->source_key)->held)
                    ->numeric()
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('discovered_statically')
                    ->label(__('capell-mail-log::package.catalogue.fields.discovered_statically'))
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('alerting')
                    ->label(__('capell-mail-log::package.source_health.filters.alerting'))
                    ->queries(
                        true: static fn (Builder $query): Builder => $query->whereNotNull('health_incidents'),
                        false: static fn (Builder $query): Builder => $query->whereNull('health_incidents'),
                    ),
                TernaryFilter::make('new')
                    ->label(__('capell-mail-log::package.catalogue.filters.new'))
                    ->queries(
                        true: static fn (Builder $query): Builder => $query->whereNull('reviewed_at'),
                        false: static fn (Builder $query): Builder => $query->whereNotNull('reviewed_at'),
                    ),
                SelectFilter::make('channel')
                    ->label(__('capell-mail-log::package.catalogue.fields.channel'))
                    ->options(static fn (): array => OutboundMessageSource::query()->whereNotNull('channel')->distinct()->orderBy('channel')->pluck('channel', 'channel')->all()),
            ])
            ->recordActions([
                Action::make('markReviewed')
                    ->label(__('capell-mail-log::package.catalogue.actions.mark_reviewed'))
                    ->icon(Heroicon::OutlinedCheck)
                    ->visible(static fn (OutboundMessageSource $record): bool => Gate::allows('review', $record))
                    ->action(static function (OutboundMessageSource $record): void {
                        Gate::authorize('review', $record);
                        MarkOutboundMessageSourceReviewedAction::run($record, auth()->user());
                    }),
                Action::make('editHealthLimits')
                    ->label(__('capell-mail-log::package.source_health.actions.edit_limits'))
                    ->icon(Heroicon::OutlinedBellAlert)
                    ->visible(static fn (OutboundMessageSource $record): bool => Gate::allows('manageHealth', $record))
                    ->modalDescription(__('capell-mail-log::package.source_health.limits.description'))
                    ->fillForm(static function (OutboundMessageSource $record): array {
                        $thresholds = OutboundMessageHealthThresholds::for($record);
                        $values = [];

                        foreach (OutboundMessageHealthMetric::cases() as $metric) {
                            $values[$metric->value] = $thresholds->limit($metric);
                        }

                        return $values;
                    })
                    ->schema(static fn (): array => array_map(
                        static fn (OutboundMessageHealthMetric $metric): TextInput => TextInput::make($metric->value)
                            ->label($metric->label())
                            ->helperText(__('capell-mail-log::package.source_health.limits.help.' . $metric->value))
                            ->numeric()
                            ->minValue(0)
                            ->maxValue($metric->isRate() ? 100 : 8760)
                            ->suffix($metric->isRate() ? '%' : __('capell-mail-log::package.source_health.limits.hours'))
                            ->required(),
                        OutboundMessageHealthMetric::cases(),
                    ))
                    ->action(static function (OutboundMessageSource $record, array $data): void {
                        Gate::authorize('manageHealth', $record);
                        SetOutboundMessageSourceHealthThresholdsAction::run($record, $data);
                    }),
                Action::make('enableEngagement')
                    ->label(__('capell-mail-log::package.catalogue.actions.enable_engagement'))
                    ->icon(Heroicon::OutlinedCursorArrowRays)
                    ->visible(static fn (OutboundMessageSource $record): bool => ! $record->track_engagement && Gate::allows('manageEngagement', $record))
                    ->action(static function (OutboundMessageSource $record): void {
                        Gate::authorize('manageEngagement', $record);
                        SetOutboundMessageSourceEngagementAction::run($record, true);
                    }),
                Action::make('disableEngagement')
                    ->label(__('capell-mail-log::package.catalogue.actions.disable_engagement'))
                    ->icon(Heroicon::OutlinedNoSymbol)
                    ->visible(static fn (OutboundMessageSource $record): bool => $record->track_engagement && Gate::allows('manageEngagement', $record))
                    ->action(static function (OutboundMessageSource $record): void {
                        Gate::authorize('manageEngagement', $record);
                        SetOutboundMessageSourceEngagementAction::run($record, false);
                    }),
            ])
            ->description(__('capell-mail-log::package.source_health.window_note', ['hours' => max(1, Config::integer('mail-log.health.window_hours', 24))]))
            ->emptyStateHeading(__('capell-mail-log::package.catalogue.empty.heading'))
            ->emptyStateDescription(__('capell-mail-log::package.catalogue.empty.description'));
    }

    #[Override]
    public static function canCreate(): bool
    {
        return false;
    }

    #[Override]
    public static function canEdit(Model $record): bool
    {
        return false;
    }

    #[Override]
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    #[Override]
    public static function canDeleteAny(): bool
    {
        return false;
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-mail-log::package.catalogue.navigation');
    }

    #[Override]
    public static function getModelLabel(): string
    {
        return (string) __('capell-mail-log::package.catalogue.singular');
    }

    /** Filament title-cases this for the page heading and breadcrumb; the labels are already written the way they should read. */
    #[Override]
    public static function getTitleCasePluralModelLabel(): string
    {
        return self::getPluralModelLabel();
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return (string) __('capell-mail-log::package.catalogue.plural');
    }

    #[Override]
    public static function shouldRegisterNavigation(): bool
    {
        return CapellCore::isPackageInstalled(MailLogServiceProvider::$packageName) && parent::shouldRegisterNavigation();
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListOutboundMessageSources::route('/'),
        ];
    }
}
