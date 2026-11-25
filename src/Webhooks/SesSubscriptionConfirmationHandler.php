<?php

declare(strict_types=1);

namespace Capell\MailLog\Webhooks;

use Capell\Core\Contracts\Webhooks\InboundWebhookHandler;
use Capell\Core\Models\InboundWebhookEvent;
use Illuminate\Support\Facades\Http;
use Override;

/**
 * Confirms an SNS subscription by opening its confirmation address. The provider only hands this
 * event over after the topic is one the site configured, the signature verified and the address is
 * an HTTPS Amazon SNS host; it is checked again here because the stored payload is read back later.
 */
final class SesSubscriptionConfirmationHandler implements InboundWebhookHandler
{
    #[Override]
    public function handle(InboundWebhookEvent $event): void
    {
        $url = $event->payload['subscribe_url'] ?? null;

        if (is_string($url) && (new SesMailLogWebhookProvider)->isSnsUrl($url)) {
            Http::timeout(5)->withoutRedirecting()->get($url)->throw();
        }
    }
}
