<?php

declare(strict_types=1);

namespace Capell\MailLog\Listeners;

use Capell\MailLog\Actions\ResolveOutboundMessageSourceAction;
use Capell\MailLog\Models\OutboundMessageSource;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells Postmark and Mailgun, per message, whether to track opens and clicks, so tracking is off
 * unless the message's source is switched on in the catalogue (and is never on for sign-in or
 * security mail), whatever the provider account defaults to. SES and Resend track at the
 * configuration set or domain, so there the log's own check is what keeps engagement off.
 *
 * Never cancels a message: it returns null.
 */
final class ApplyEngagementTrackingListener
{
    public function handle(MessageSending $event): null
    {
        try {
            $mailer = $event->data['mailer'] ?? null;
            $transport = is_string($mailer) ? Config::get('mail.mailers.' . $mailer . '.transport') : null;

            if (! in_array($transport, ['postmark', 'mailgun'], true)) {
                return null;
            }

            $source = ResolveOutboundMessageSourceAction::run($event->data);
            $row = OutboundMessageSource::query()->where('source_key', $source->key())->first();
            $on = $row instanceof OutboundMessageSource && $row->recordsEngagement();
            $headers = $event->message->getHeaders();

            if ($transport === 'postmark') {
                $headers->remove('X-PM-TrackOpens');
                $headers->remove('X-PM-TrackLinks');
                $headers->addTextHeader('X-PM-TrackOpens', $on ? 'true' : 'false');
                $headers->addTextHeader('X-PM-TrackLinks', $on ? 'HtmlAndText' : 'None');
            } else {
                $headers->remove('X-Mailgun-Track-Opens');
                $headers->remove('X-Mailgun-Track-Clicks');
                $headers->addTextHeader('X-Mailgun-Track-Opens', $on ? 'yes' : 'no');
                $headers->addTextHeader('X-Mailgun-Track-Clicks', $on ? 'yes' : 'no');
            }
        } catch (Throwable $throwable) {
            Log::warning('Mail log could not set the tracking headers.', ['exception' => $throwable::class]);
        }

        return null;
    }
}
