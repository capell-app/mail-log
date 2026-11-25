<?php

declare(strict_types=1);

namespace Capell\MailLog\Webhooks;

use Capell\Core\Contracts\Webhooks\InboundWebhookHandler;
use Capell\Core\Models\InboundWebhookEvent;
use Capell\MailLog\Actions\ApplyMailProviderEventAction;
use Capell\MailLog\Data\MailProviderEventData;
use Override;

/**
 * Applies a verified Mailgun, SES or Resend event; each provider reduces its webhook to the same stored payload.
 */
final class MailProviderEventWebhookHandler implements InboundWebhookHandler
{
    #[Override]
    public function handle(InboundWebhookEvent $event): void
    {
        ApplyMailProviderEventAction::run(MailProviderEventData::fromStoredPayload($event->payload));
    }
}
