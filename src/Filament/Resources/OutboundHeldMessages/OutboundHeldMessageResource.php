<?php

declare(strict_types=1);

namespace Capell\MailLog\Filament\Resources\OutboundHeldMessages;

use BackedEnum;
use Capell\Core\Facades\CapellCore;
use Capell\MailLog\Actions\DiscardHeldOutboundMessagesAction;
use Capell\MailLog\Actions\ReleaseHeldOutboundMessagesAction;
use Capell\MailLog\Enums\HeldOutboundMessageStatus;
use Capell\MailLog\Filament\Clusters\MailLogCluster;
use Capell\MailLog\Filament\Resources\OutboundHeldMessages\Pages\ListOutboundHeldMessages;
use Capell\MailLog\Models\OutboundHeldMessage;
use Capell\MailLog\Providers\MailLogServiceProvider;
use Capell\MailLog\Support\MessageSourceName;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Override;

/**
 * Messages the circuit breaker kept back. Shows the source, channel, reason and outcome only; the
 * held message itself is never displayed.
 */
final class OutboundHeldMessageResource extends Resource
{
    protected static ?string $cluster = MailLogCluster::class;

    protected static ?string $slug = 'held';

    protected static ?string $model = OutboundHeldMessage::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldExclamation;

    protected static bool $isGloballySearchable = false;

    protected static ?int $navigationSort = 62;

    #[Override]
    public static function form(Schema $schema): Schema
    {
        return $schema;
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('held_at', 'desc')
            ->columns([
                TextColumn::make('status')
                    ->label(__('capell-mail-log::package.breaker.fields.status'))
                    ->formatStateUsing(static fn (HeldOutboundMessageStatus $state): string => (string) __('capell-mail-log::package.breaker.statuses.' . $state->value))
                    ->badge()
                    ->color(static fn (HeldOutboundMessageStatus $state): string => match ($state) {
                        HeldOutboundMessageStatus::Held => 'danger',
                        HeldOutboundMessageStatus::Sending => 'warning',
                        HeldOutboundMessageStatus::Released => 'success',
                        HeldOutboundMessageStatus::Discarded => 'gray',
                    }),
                TextColumn::make('source_key')
                    ->label(__('capell-mail-log::package.breaker.fields.source'))
                    ->formatStateUsing(static fn (string $state): string => MessageSourceName::fromKey($state))
                    ->tooltip(static fn (OutboundHeldMessage $record): string => $record->source_key)
                    ->searchable(),
                TextColumn::make('channel')
                    ->label(__('capell-mail-log::package.catalogue.fields.channel'))
                    ->placeholder(__('capell-mail-log::package.catalogue.channel_unknown')),
                TextColumn::make('reason')
                    ->label(__('capell-mail-log::package.breaker.fields.reason'))
                    ->formatStateUsing(static fn (BackedEnum $state): string => (string) __('capell-mail-log::package.breaker.reasons.' . $state->value)),
                TextColumn::make('held_at')
                    ->label(__('capell-mail-log::package.breaker.fields.held_at'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('decided_at')
                    ->label(__('capell-mail-log::package.breaker.fields.decided_at'))
                    ->dateTime()
                    ->placeholder(__('capell-mail-log::package.breaker.undecided')),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('capell-mail-log::package.breaker.fields.status'))
                    ->options(collect(HeldOutboundMessageStatus::cases())->mapWithKeys(static fn (HeldOutboundMessageStatus $status): array => [$status->value => (string) __('capell-mail-log::package.breaker.statuses.' . $status->value)])->all()),
            ])
            ->recordActions([
                self::releaseAction(Action::make('release'))
                    ->visible(static fn (OutboundHeldMessage $record): bool => $record->isReleasable() && Gate::allows('manage', OutboundHeldMessage::class))
                    ->action(static function (OutboundHeldMessage $record): void {
                        self::release([$record->getKey()]);
                    }),
                self::discardAction(Action::make('discard'))
                    ->visible(static fn (OutboundHeldMessage $record): bool => $record->status === HeldOutboundMessageStatus::Held && Gate::allows('manage', OutboundHeldMessage::class))
                    ->action(static function (OutboundHeldMessage $record): void {
                        self::discard([$record->getKey()]);
                    }),
            ])
            ->toolbarActions([
                self::releaseAction(BulkAction::make('releaseSelected'))
                    ->visible(static fn (): bool => Gate::allows('manage', OutboundHeldMessage::class))
                    ->action(static function (Collection $records): void {
                        self::release($records->modelKeys());
                    }),
                self::discardAction(BulkAction::make('discardSelected'))
                    ->visible(static fn (): bool => Gate::allows('manage', OutboundHeldMessage::class))
                    ->action(static function (Collection $records): void {
                        self::discard($records->modelKeys());
                    }),
            ])
            ->emptyStateHeading(__('capell-mail-log::package.breaker.empty.heading'))
            ->emptyStateDescription(__('capell-mail-log::package.breaker.empty.description'));
    }

    /** @param  array<int, mixed>  $ids */
    public static function release(array $ids): void
    {
        Gate::authorize('manage', OutboundHeldMessage::class);
        $sent = ReleaseHeldOutboundMessagesAction::run(self::ids($ids), auth()->user());

        Notification::make()
            ->title(__('capell-mail-log::package.breaker.actions.released', ['count' => $sent, 'failed' => count($ids) - $sent]))
            ->status($sent === count($ids) ? 'success' : 'warning')
            ->send();
    }

    /** @param  array<int, mixed>  $ids */
    public static function discard(array $ids): void
    {
        Gate::authorize('manage', OutboundHeldMessage::class);
        $discarded = DiscardHeldOutboundMessagesAction::run(self::ids($ids), auth()->user());

        Notification::make()
            ->title(__('capell-mail-log::package.breaker.actions.discarded', ['count' => $discarded]))
            ->success()
            ->send();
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
        return (string) __('capell-mail-log::package.breaker.navigation');
    }

    #[Override]
    public static function getModelLabel(): string
    {
        return (string) __('capell-mail-log::package.breaker.singular');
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
        return (string) __('capell-mail-log::package.breaker.plural');
    }

    #[Override]
    public static function shouldRegisterNavigation(): bool
    {
        return CapellCore::isPackageInstalled(MailLogServiceProvider::$packageName) && parent::shouldRegisterNavigation();
    }

    /** @return array<string, mixed> */
    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListOutboundHeldMessages::route('/'),
        ];
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return list<int>
     */
    private static function ids(array $ids): array
    {
        return array_values(array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $ids));
    }

    /**
     * @template T of Action|BulkAction
     *
     * @param  T  $action
     * @return T
     */
    private static function releaseAction(Action|BulkAction $action): Action|BulkAction
    {
        return $action
            ->label(__('capell-mail-log::package.breaker.actions.release'))
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->requiresConfirmation()
            ->modalDescription(__('capell-mail-log::package.breaker.actions.release_confirm'));
    }

    /**
     * @template T of Action|BulkAction
     *
     * @param  T  $action
     * @return T
     */
    private static function discardAction(Action|BulkAction $action): Action|BulkAction
    {
        return $action
            ->label(__('capell-mail-log::package.breaker.actions.discard'))
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('capell-mail-log::package.breaker.actions.discard_confirm'));
    }
}
