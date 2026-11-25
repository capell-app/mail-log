<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\MailLog\Filament\Resources\OutboundMessageSources\OutboundMessageSourceResource;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\OutboundMessageSource;
use Filament\Actions\Action as FilamentNotificationAction;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Sends one admin-panel notification about a source the site has never sent before, to every
 * global administrator allowed to read the mail log. The message itself is not held.
 *
 * The notification is itself an outbound message (on the database channel), so notifications
 * raised while this one is being sent are skipped rather than announced in a loop.
 *
 * @method static int run(OutboundMessageSource $source)
 */
final class NotifyAdminsOfNewOutboundMessageAction
{
    use AsFake;
    use AsObject;

    private static bool $notifying = false;

    public function handle(OutboundMessageSource $source): int
    {
        if (self::$notifying || ! class_exists(FilamentNotification::class)) {
            return 0;
        }

        self::$notifying = true;

        try {
            $recipients = $this->recipients();

            if ($recipients === []) {
                return 0;
            }

            FilamentNotification::make()
                ->title(__('capell-mail-log::package.catalogue.notification.title'))
                ->body(__('capell-mail-log::package.catalogue.notification.body', [
                    'source' => $source->source_class === null ? __('capell-mail-log::package.catalogue.unattributed') : class_basename($source->source_class),
                    'channel' => $source->channel ?? __('capell-mail-log::package.fields.unknown'),
                    'package' => $source->owning_package ?? __('capell-mail-log::package.fields.unknown'),
                ]))
                ->icon('heroicon-o-envelope')
                ->warning()
                ->actions([
                    FilamentNotificationAction::make('review')
                        ->label(__('capell-mail-log::package.catalogue.notification.review'))
                        ->url(OutboundMessageSourceResource::getUrl('index'))
                        ->markAsRead(),
                ])
                ->sendToDatabase($recipients);

            return count($recipients);
        } catch (Throwable $throwable) {
            Log::warning('Mail log could not notify administrators about a new message source.', ['exception' => $throwable::class]);

            return 0;
        } finally {
            self::$notifying = false;
        }
    }

    /**
     * Users the mail log policy lets read the log: global administrators holding the permission
     * directly, through a role, or through a super-admin role that the permission gate grants
     * everything. Only users with some role or permission are considered.
     *
     * @return list<Model>
     */
    private function recipients(): array
    {
        $model = Config::string('auth.providers.users.model', '');

        if ($model === '' || ! is_subclass_of($model, Model::class) || ! method_exists($model, 'roles') || ! method_exists($model, 'permissions')) {
            return [];
        }

        $candidates = $model::query()
            ->where(static fn (Builder $query): Builder => $query->whereHas('roles')->orWhereHas('permissions'))
            ->get()
            ->all();

        return array_values(array_filter(
            $candidates,
            static fn (Model $user): bool => Gate::forUser($user)->allows('viewAny', MailLogEntry::class),
        ));
    }
}
