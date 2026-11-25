<?php

declare(strict_types=1);

namespace Capell\MailLog\Webhooks;

use Capell\Core\Data\Webhooks\InboundWebhookData;
use Capell\Core\Exceptions\InboundWebhookRejectedException;
use Capell\Core\Support\Webhooks\HmacTimestampSignature;
use Capell\MailLog\Data\MailProviderEventData;
use Capell\MailLog\Enums\MailProviderEventType;
use Capell\MailLog\Support\MailErrorText;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Override;

/**
 * Receives Mailgun's delivered, failed, complained, opened and clicked webhooks.
 *
 * Mailgun puts `signature.timestamp`, `signature.token` and `signature.signature` in the JSON body:
 * the signature is the hex HMAC-SHA256 of the timestamp followed by the token, under the account's
 * HTTP webhook signing key. The request is refused unless a key is configured, the signature
 * matches in constant time and the timestamp is inside the replay window. Core deduplicates on
 * Mailgun's event id.
 *
 * Only a permanent failure is a bounce; a temporary failure is ignored because Mailgun is still
 * retrying it. The recipient is kept only as a keyed hash; the IP address, user agent, geolocation
 * and clicked URL Mailgun sends with an engagement event are dropped.
 */
final class MailgunMailLogWebhookProvider extends AbstractMailProviderWebhookProvider
{
    public const string KEY = 'mail-log.mailgun';

    #[Override]
    public function key(): string
    {
        return self::KEY;
    }

    #[Override]
    public function verify(Request $request): InboundWebhookData
    {
        $body = $this->decode($request->getContent());
        $signature = is_array($body['signature'] ?? null) ? $body['signature'] : [];
        $key = Config::get('mail-log.mailgun.webhook_signing_key');

        $timestamp = $signature['timestamp'] ?? null;
        $token = $signature['token'] ?? null;
        $given = $signature['signature'] ?? null;

        throw_unless(is_string($key) && $key !== '', $this->reject(InboundWebhookRejectedException::REASON_SIGNATURE, 'no Mailgun signing key is configured'));
        throw_unless(is_string($timestamp) && ctype_digit($timestamp) && is_string($token) && $token !== '' && is_string($given), $this->reject(InboundWebhookRejectedException::REASON_MALFORMED, 'the signature block is missing or malformed'));
        throw_unless(hash_equals(hash_hmac('sha256', $timestamp . $token, $key), strtolower($given)), $this->reject(InboundWebhookRejectedException::REASON_SIGNATURE, 'the signature does not match'));
        throw_if(abs(time() - (int) $timestamp) > $this->tolerance(), $this->reject(InboundWebhookRejectedException::REASON_TIMESTAMP, 'the signed timestamp is outside the replay window'));

        $data = is_array($body['event-data'] ?? null) ? $body['event-data'] : [];
        $name = is_string($data['event'] ?? null) ? $data['event'] : '';
        $eventId = is_string($data['id'] ?? null) ? $data['id'] : '';

        throw_if($name === '' || $eventId === '', $this->reject(InboundWebhookRejectedException::REASON_MALFORMED, 'the event name or id is missing'));

        $message = is_array($data['message'] ?? null) ? $data['message'] : [];
        $headers = is_array($message['headers'] ?? null) ? $message['headers'] : [];
        $messageId = $this->messageId($headers['message-id'] ?? null);
        $severity = is_string($data['severity'] ?? null) ? $data['severity'] : null;

        $type = match ($name) {
            'delivered' => MailProviderEventType::Delivered,
            'failed' => $severity === 'permanent' ? MailProviderEventType::Bounced : null,
            'complained' => MailProviderEventType::Complained,
            'opened' => MailProviderEventType::Opened,
            'clicked' => MailProviderEventType::Clicked,
            default => null,
        };

        $status = is_array($data['delivery-status'] ?? null) ? $data['delivery-status'] : [];
        $reason = is_string($status['description'] ?? null) && $status['description'] !== '' ? $status['description'] : ($status['message'] ?? null);

        $event = new MailProviderEventData(
            provider: 'mailgun',
            type: $type ?? MailProviderEventType::Delivered,
            messageId: $messageId,
            occurredAt: $this->time($data['timestamp'] ?? null),
            permanent: $type === MailProviderEventType::Bounced,
            bounceType: $type === MailProviderEventType::Bounced ? 'Permanent' : null,
            description: $type === MailProviderEventType::Bounced && is_string($reason) ? mb_substr(MailErrorText::sanitise($reason), 0, self::DESCRIPTION_LENGTH) : null,
            recipientHashes: $this->hashes([$data['recipient'] ?? null]),
        );

        return $this->inbound('mailgun:' . $eventId, $type instanceof MailProviderEventType ? $type->value : 'ignored.' . $name, $event);
    }

    private function tolerance(): int
    {
        return max(1, min(HmacTimestampSignature::MAX_TOLERANCE_SECONDS, Config::integer('mail-log.webhook_tolerance_seconds', HmacTimestampSignature::DEFAULT_TOLERANCE_SECONDS)));
    }
}
