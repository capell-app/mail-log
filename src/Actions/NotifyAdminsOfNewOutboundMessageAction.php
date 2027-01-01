<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\MailLog\Filament\Resources\OutboundMessageSources\OutboundMessageSourceResource;
use Capell\MailLog\Models\OutboundMessageSource;
use Capell\MailLog\Support\InTheirLanguage;
use Capell\MailLog\Support\MailLogAdministrators;
use Filament\Actions\Action as FilamentNotificationAction;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Database\Eloquent\Model;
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
            $recipients = MailLogAdministrators::all();

            if ($recipients === []) {
                return 0;
            }

            InTheirLanguage::tell($recipients, static fn (Model $person): FilamentNotification => FilamentNotification::make()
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
                ->sendToDatabase($person));

            return count($recipients);
        } catch (Throwable $throwable) {
            Log::warning('Mail log could not notify administrators about a new message source.', ['exception' => $throwable::class]);

            return 0;
        } finally {
            self::$notifying = false;
        }
    }
}
