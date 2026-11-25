<?php

declare(strict_types=1);

namespace Capell\MailLog\Webhooks;

use Capell\Core\Contracts\Webhooks\InboundWebhookProvider;
use Capell\Core\Data\Webhooks\InboundWebhookData;
use Capell\Core\Exceptions\InboundWebhookRejectedException;
use Capell\MailLog\Data\MailProviderEventData;
use Capell\MailLog\Enums\MailProviderEventType;
use Capell\MailLog\Models\MailLogRecipient;
use Carbon\CarbonImmutable;
use JsonException;
use Override;
use Throwable;

/**
 * What Mailgun, SES and Resend webhooks share: they are signed (so the signature is checked before
 * any of the body is read), decoded as JSON, reduced to a MailProviderEventData that keeps only
 * keyed recipient hashes, and handled by one handler. Subclasses check their provider's signature
 * and map its event names; a type they do not map is stored as ignored.
 */
abstract class AbstractMailProviderWebhookProvider implements InboundWebhookProvider
{
    protected const int DESCRIPTION_LENGTH = 300;

    #[Override]
    public function handlerFor(string $type): ?string
    {
        return in_array($type, MailProviderEventType::values(), true) ? MailProviderEventWebhookHandler::class : null;
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function decode(string $content): array
    {
        try {
            $body = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw InboundWebhookRejectedException::because(InboundWebhookRejectedException::REASON_MALFORMED, 'the body is not valid JSON');
        }

        throw_unless(is_array($body), InboundWebhookRejectedException::because(InboundWebhookRejectedException::REASON_MALFORMED, 'the body is not a JSON object'));

        return $body;
    }

    protected function reject(string $reason, string $explanation): InboundWebhookRejectedException
    {
        return InboundWebhookRejectedException::because($reason, $explanation);
    }

    /**
     * @param  array<array-key, mixed>  $addresses
     * @return list<string>
     */
    protected function hashes(array $addresses): array
    {
        $hashes = [];

        foreach ($addresses as $address) {
            $hash = MailLogRecipient::hashAddress($address);

            if ($hash !== null) {
                $hashes[] = $hash;
            }
        }

        return array_values(array_unique($hashes));
    }

    protected function time(mixed $value): CarbonImmutable
    {
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            return CarbonImmutable::createFromTimestampUTC((int) $value);
        }

        if (! is_string($value) || $value === '') {
            return CarbonImmutable::now();
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            throw $this->reject(InboundWebhookRejectedException::REASON_MALFORMED, 'the event time is not a date');
        }
    }

    protected function inbound(string $eventId, string $type, MailProviderEventData $event): InboundWebhookData
    {
        return new InboundWebhookData(
            eventId: mb_substr($eventId, 0, InboundWebhookData::MAX_IDENTIFIER_LENGTH),
            type: $type,
            occurredAt: $event->occurredAt,
            payload: $event->toPayload(),
            subject: 'message:' . mb_substr($event->messageId, 0, 180),
        );
    }

    protected function messageId(mixed $value): string
    {
        $id = is_string($value) ? trim($value) : '';

        throw_if($id === '', $this->reject(InboundWebhookRejectedException::REASON_MALFORMED, 'the message id is missing'));

        return mb_substr($id, 0, 191);
    }
}
