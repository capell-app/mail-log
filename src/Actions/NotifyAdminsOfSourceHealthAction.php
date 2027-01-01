<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\Admin\Actions\Notifications\ResolveAdminNotificationRecipientsAction;
use Capell\MailLog\Enums\OutboundMessageHealthMetric;
use Capell\MailLog\Filament\Resources\OutboundMessageSources\OutboundMessageSourceResource;
use Capell\MailLog\Models\OutboundMessageSource;
use Capell\MailLog\Support\InTheirLanguage;
use Filament\Actions\Action as FilamentNotificationAction;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Sends one admin-panel notification for the incidents a source opened or closed in a run, to the
 * administrators subscribed to the mail health group. The notice lists every metric at once, so a
 * source breaching two limits is one message, and it carries no recipient addresses or message text.
 *
 * @method static int run(OutboundMessageSource $source, array<string, array{value: float, limit: float, opened_at?: string}> $incidents, bool $recovered)
 */
final class NotifyAdminsOfSourceHealthAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<string, array<string, mixed>>  $incidents  metric value => value and limit
     * @return int the number of administrators notified
     */
    public function handle(OutboundMessageSource $source, array $incidents, bool $recovered): int
    {
        if ($incidents === [] || ! class_exists(FilamentNotification::class)) {
            return 0;
        }

        try {
            $recipients = ResolveAdminNotificationRecipientsAction::run(Config::string('mail-log.health.notification_group', 'mail_log_health_alerts'))->all();

            if ($recipients === []) {
                return 0;
            }

            InTheirLanguage::tell($recipients, fn (Model $person): FilamentNotification => FilamentNotification::make()
                ->title($recovered
                    ? (string) __('capell-mail-log::package.source_health.notification.recovered_title', ['source' => $this->name($source)])
                    : (string) __('capell-mail-log::package.source_health.notification.alert_title', ['source' => $this->name($source)]))
                ->body($this->body($incidents, $recovered))
                ->icon($recovered ? 'heroicon-o-check-circle' : 'heroicon-o-exclamation-triangle')
                ->actions([
                    FilamentNotificationAction::make('review')
                        ->label(__('capell-mail-log::package.source_health.notification.review'))
                        ->url(OutboundMessageSourceResource::getUrl('index'))
                        ->markAsRead(),
                ])
                ->status($recovered ? 'success' : 'warning')
                ->sendToDatabase($person));

            return count($recipients);
        } catch (Throwable $throwable) {
            Log::warning('Mail log could not notify administrators about a message source health change.', ['exception' => $throwable::class]);

            return 0;
        }
    }

    private function name(OutboundMessageSource $source): string
    {
        return $source->source_class === null ? (string) __('capell-mail-log::package.catalogue.unattributed') : class_basename($source->source_class);
    }

    /**
     * @param  array<string, array<string, mixed>>  $incidents
     */
    private function body(array $incidents, bool $recovered): string
    {
        $lines = [];

        foreach ($incidents as $metric => $incident) {
            $metric = OutboundMessageHealthMetric::tryFrom($metric);

            if (! $metric instanceof OutboundMessageHealthMetric) {
                continue;
            }

            $value = $incident['value'] ?? 0;
            $limit = $incident['limit'] ?? 0;
            $lines[] = (string) __('capell-mail-log::package.source_health.notification.' . ($recovered ? 'recovered_line' : 'alert_line') . ($metric->isRate() ? '' : '_silence'), [
                'metric' => $metric->label(),
                'value' => is_numeric($value) ? round((float) $value, 2) : 0,
                'limit' => is_numeric($limit) ? round((float) $limit, 2) : 0,
            ]);
        }

        return implode("\n", $lines);
    }
}
