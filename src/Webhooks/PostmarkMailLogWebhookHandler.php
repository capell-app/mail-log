<?php

declare(strict_types=1);

namespace Capell\MailLog\Webhooks;

use Capell\Core\Contracts\Webhooks\InboundWebhookHandler;
use Capell\Core\Models\InboundWebhookEvent;
use Capell\MailLog\Actions\ApplyPostmarkMailEventAction;
use Capell\MailLog\Data\PostmarkMailEventData;
use Override;

final class PostmarkMailLogWebhookHandler implements InboundWebhookHandler
{
    #[Override]
    public function handle(InboundWebhookEvent $event): void
    {
        ApplyPostmarkMailEventAction::run(PostmarkMailEventData::fromStoredPayload($event->payload));
    }
}
