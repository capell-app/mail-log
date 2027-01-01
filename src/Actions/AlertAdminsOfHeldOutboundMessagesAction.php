<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\Core\Data\Messaging\OutboundMessageSourceData;
use Capell\MailLog\Filament\Resources\OutboundHeldMessages\OutboundHeldMessageResource;
use Capell\MailLog\Models\OutboundMessageBreaker;
use Capell\MailLog\Notifications\OutboundMessagesHeldNotification;
use Capell\MailLog\Support\InTheirLanguage;
use Capell\MailLog\Support\MailLogAdministrators;
use Filament\Actions\Action as FilamentNotificationAction;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Tells administrators straight away that the circuit breaker is holding messages: always in the
 * admin panel, which uses no outbound channel, and by every configured outside route except the
 * channel being held. When everything is paused, mail is not used. Each route is tried on its own,
 * so one failing route never stops the others or the hold.
 *
 * @method static int run(OutboundMessageBreaker $breaker, OutboundMessageSourceData $source)
 */
final class AlertAdminsOfHeldOutboundMessagesAction
{
    use AsFake;
    use AsObject;

    /** @return int the number of routes the alert went out on */
    public function handle(OutboundMessageBreaker $breaker, OutboundMessageSourceData $source): int
    {
        $summary = $this->summary($breaker, $source);
        $heldChannel = $breaker->isGlobal() ? null : $source->channel;
        $routes = 0;

        $routes += $this->attempt('admin panel', fn (): bool => $this->notifyPanel($breaker, $source));

        if (! $breaker->isGlobal() && $heldChannel !== 'mail') {
            $routes += $this->attempt('mail', fn (): bool => $this->notifyMail($summary));
        }

        if ($heldChannel === null || ! str_contains($heldChannel, 'slack')) {
            $routes += $this->attempt('Slack', fn (): bool => $this->notifySlack($summary));
        }

        return $routes;
    }

    private function summary(OutboundMessageBreaker $breaker, OutboundMessageSourceData $source): string
    {
        if ($breaker->isGlobal()) {
            return (string) __('capell-mail-log::package.breaker.alert.global_body');
        }

        return (string) __('capell-mail-log::package.breaker.alert.source_body', [
            'source' => $source->sourceClass === null ? __('capell-mail-log::package.catalogue.unattributed') : class_basename($source->sourceClass),
            'channel' => $source->channel ?? __('capell-mail-log::package.fields.unknown'),
            'reason' => __('capell-mail-log::package.breaker.reasons.' . $breaker->reason->value),
        ]);
    }

    private function notifyPanel(OutboundMessageBreaker $breaker, OutboundMessageSourceData $source): bool
    {
        $recipients = MailLogAdministrators::all();

        if ($recipients === [] || ! class_exists(FilamentNotification::class)) {
            return false;
        }

        InTheirLanguage::tell($recipients, fn (Model $person): FilamentNotification => FilamentNotification::make()
            ->title(__('capell-mail-log::package.breaker.alert.title'))
            ->body($this->summary($breaker, $source))
            ->icon('heroicon-o-shield-exclamation')
            ->danger()
            ->actions([
                FilamentNotificationAction::make('review')
                    ->label(__('capell-mail-log::package.breaker.alert.review'))
                    ->url(OutboundHeldMessageResource::getUrl('index'))
                    ->markAsRead(),
            ])
            ->sendToDatabase($person));

        return true;
    }

    private function notifyMail(string $summary): bool
    {
        /** @var list<string> $addresses */
        $addresses = array_values(array_filter((array) Config::get('mail-log.breaker.alerts.mail_to', []), is_string(...)));

        if ($addresses === []) {
            return false;
        }

        Notification::route('mail', $addresses)->notifyNow(new OutboundMessagesHeldNotification($summary, OutboundHeldMessageResource::getUrl('index')));

        return true;
    }

    private function notifySlack(string $summary): bool
    {
        $url = Config::get('mail-log.breaker.alerts.slack_webhook_url');

        if (! is_string($url) || ! str_starts_with($url, 'https://')) {
            return false;
        }

        Http::timeout(5)->connectTimeout(3)->post($url, [
            'text' => __('capell-mail-log::package.breaker.alert.title') . "\n" . $summary,
        ])->throw();

        return true;
    }

    /** @param  callable(): bool  $route */
    private function attempt(string $name, callable $route): int
    {
        try {
            return $route() ? 1 : 0;
        } catch (Throwable $throwable) {
            Log::warning('Mail log could not alert administrators about held messages.', ['route' => $name, 'exception' => $throwable::class]);

            return 0;
        }
    }
}
