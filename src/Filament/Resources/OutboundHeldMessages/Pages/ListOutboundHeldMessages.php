<?php

declare(strict_types=1);

namespace Capell\MailLog\Filament\Resources\OutboundHeldMessages\Pages;

use Capell\MailLog\Actions\SetOutboundMessageBreakerAction;
use Capell\MailLog\Enums\HeldOutboundMessageStatus;
use Capell\MailLog\Filament\Resources\OutboundHeldMessages\OutboundHeldMessageResource;
use Capell\MailLog\Models\OutboundHeldMessage;
use Capell\MailLog\Models\OutboundMessageBreaker;
use Capell\MailLog\Support\MessageSourceName;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Override;

/**
 * Lists held messages, with the switches that pause or resume every outbound message and resume a
 * held source.
 */
final class ListOutboundHeldMessages extends ListRecords
{
    /** @return class-string<OutboundHeldMessageResource> */
    #[Override]
    public static function getResource(): string
    {
        return OutboundHeldMessageResource::class;
    }

    /** @return array<string, Tab> */
    #[Override]
    public function getTabs(): array
    {
        $heldCount = self::getResource()::getEloquentQuery()
            ->reorder()
            ->where('status', HeldOutboundMessageStatus::Held)
            ->count();

        return [
            'all' => Tab::make(__('capell-mail-log::package.tabs.all')),
            'held' => Tab::make(__('capell-mail-log::package.breaker.statuses.held'))
                ->badge($heldCount ?: null)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', HeldOutboundMessageStatus::Held)),
        ];
    }

    /** Open on the messages waiting for a decision; "All" shows the decided ones too. */
    #[Override]
    public function getDefaultActiveTab(): string
    {
        return 'held';
    }

    #[Override]
    public function getSubheading(): string
    {
        if (OutboundMessageBreaker::query()->where('scope_key', OutboundMessageBreaker::GLOBAL_SCOPE)->exists()) {
            return (string) __('capell-mail-log::package.breaker.subheading_paused');
        }

        return (string) __('capell-mail-log::package.breaker.subheading');
    }

    /** @return array<int, mixed> */
    #[Override]
    protected function getHeaderActions(): array
    {
        $canManage = static fn (): bool => Gate::allows('manage', OutboundHeldMessage::class);
        $paused = static fn (): bool => OutboundMessageBreaker::query()->where('scope_key', OutboundMessageBreaker::GLOBAL_SCOPE)->exists();

        return [
            Action::make('resumeSource')
                ->label(__('capell-mail-log::package.breaker.actions.resume_source'))
                ->icon(Heroicon::OutlinedPlay)
                ->visible(static fn (): bool => $canManage() && OutboundMessageBreaker::query()->where('scope_key', '!=', OutboundMessageBreaker::GLOBAL_SCOPE)->exists())
                ->schema([
                    Select::make('scope_key')
                        ->label(__('capell-mail-log::package.breaker.fields.source'))
                        ->options(static fn (): array => OutboundMessageBreaker::query()->where('scope_key', '!=', OutboundMessageBreaker::GLOBAL_SCOPE)->get(['id', 'scope_key'])->mapWithKeys(static fn (OutboundMessageBreaker $breaker): array => [$breaker->scope_key => MessageSourceName::fromKey($breaker->scope_key)])->all())
                        ->required(),
                ])
                ->modalDescription(__('capell-mail-log::package.breaker.actions.resume_source_confirm'))
                ->action(static function (array $data): void {
                    Gate::authorize('manage', OutboundHeldMessage::class);
                    SetOutboundMessageBreakerAction::run((string) $data['scope_key'], false, auth()->user());
                }),
            Action::make('pauseAll')
                ->label(__('capell-mail-log::package.breaker.actions.pause'))
                ->icon(Heroicon::OutlinedPause)
                ->color('danger')
                ->visible(static fn (): bool => $canManage() && ! $paused())
                ->requiresConfirmation()
                ->modalDescription(__('capell-mail-log::package.breaker.actions.pause_confirm'))
                ->action(static function (): void {
                    Gate::authorize('manage', OutboundHeldMessage::class);
                    SetOutboundMessageBreakerAction::run(OutboundMessageBreaker::GLOBAL_SCOPE, true, auth()->user());
                }),
            Action::make('resumeAll')
                ->label(__('capell-mail-log::package.breaker.actions.resume'))
                ->icon(Heroicon::OutlinedPlay)
                ->visible(static fn (): bool => $canManage() && $paused())
                ->requiresConfirmation()
                ->modalDescription(__('capell-mail-log::package.breaker.actions.resume_confirm'))
                ->action(static function (): void {
                    Gate::authorize('manage', OutboundHeldMessage::class);
                    SetOutboundMessageBreakerAction::run(OutboundMessageBreaker::GLOBAL_SCOPE, false, auth()->user());
                }),
        ];
    }
}
