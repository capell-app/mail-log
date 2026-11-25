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
 * Receives Resend's delivered, bounced, complained, opened and clicked webhooks.
 *
 * Resend signs with Svix: the `svix-id`, `svix-timestamp` and `svix-signature` headers carry a
 * space-separated list of `v1,<base64>` values, each the HMAC-SHA256 of `<id>.<timestamp>.<body>`
 * under the base64 key behind the `whsec_` signing secret. The request is refused unless a secret
 * is configured, a signature matches in constant time and the timestamp is inside the replay
 * window. Core deduplicates on the Svix id.
 *
 * The recipient is kept only as a keyed hash; the IP address, user agent and clicked link Resend
 * sends with an engagement event are dropped.
 */
final class ResendMailLogWebhookProvider extends AbstractMailProviderWebhookProvider
{
    public const string KEY = 'mail-log.resend';

    #[Override]
    public function key(): string
    {
        return self::KEY;
    }

    #[Override]
    public function verify(Request $request): InboundWebhookData
    {
        $content = $request->getContent();
        $id = (string) $request->header('svix-id', '');
        $timestamp = (string) $request->header('svix-timestamp', '');
        $signatures = (string) $request->header('svix-signature', '');

        $secret = $this->secret();

        throw_if($id === '' || ! ctype_digit($timestamp) || $signatures === '', $this->reject(InboundWebhookRejectedException::REASON_MALFORMED, 'the Svix headers are missing or malformed'));
        throw_unless($this->signatureMatches($secret, $id, $timestamp, $content, $signatures), $this->reject(InboundWebhookRejectedException::REASON_SIGNATURE, 'the signature does not match'));
        throw_if(abs(time() - (int) $timestamp) > $this->tolerance(), $this->reject(InboundWebhookRejectedException::REASON_TIMESTAMP, 'the signed timestamp is outside the replay window'));

        $body = $this->decode($content);
        $name = is_string($body['type'] ?? null) ? $body['type'] : '';
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        $bounce = is_array($data['bounce'] ?? null) ? $data['bounce'] : [];
        $bounceType = is_string($bounce['type'] ?? null) ? $bounce['type'] : null;

        throw_if($name === '', $this->reject(InboundWebhookRejectedException::REASON_MALFORMED, 'the event type is missing'));

        $type = match ($name) {
            'email.delivered' => MailProviderEventType::Delivered,
            'email.bounced' => MailProviderEventType::Bounced,
            'email.complained' => MailProviderEventType::Complained,
            'email.opened' => MailProviderEventType::Opened,
            'email.clicked' => MailProviderEventType::Clicked,
            default => null,
        };

        $recipients = is_array($data['to'] ?? null) ? $data['to'] : [];
        $message = is_string($bounce['message'] ?? null) ? $bounce['message'] : null;

        $event = new MailProviderEventData(
            provider: 'resend',
            type: $type ?? MailProviderEventType::Delivered,
            messageId: $this->messageId($data['email_id'] ?? null),
            occurredAt: $this->time($body['created_at'] ?? null),
            permanent: $type === MailProviderEventType::Bounced && $bounceType === 'Permanent',
            bounceType: $type === MailProviderEventType::Bounced ? $bounceType : null,
            description: $type === MailProviderEventType::Bounced && $message !== null ? mb_substr(MailErrorText::sanitise($message), 0, self::DESCRIPTION_LENGTH) : null,
            recipientHashes: $this->hashes($recipients),
        );

        return $this->inbound('resend:' . $id, $type instanceof MailProviderEventType ? $type->value : 'ignored.' . $name, $event);
    }

    private function secret(): string
    {
        $configured = Config::get('mail-log.resend.webhook_secret');

        throw_unless(is_string($configured) && $configured !== '', $this->reject(InboundWebhookRejectedException::REASON_SIGNATURE, 'no Resend signing secret is configured'));

        $decoded = base64_decode(str_starts_with($configured, 'whsec_') ? substr($configured, 6) : $configured, true);

        throw_if($decoded === false || $decoded === '', $this->reject(InboundWebhookRejectedException::REASON_SIGNATURE, 'the configured Resend signing secret is not valid base64'));

        return $decoded;
    }

    private function signatureMatches(string $secret, string $id, string $timestamp, string $content, string $header): bool
    {
        $expected = base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $content, $secret, true));

        foreach (explode(' ', $header) as $entry) {
            [$version, $signature] = array_pad(explode(',', trim($entry), 2), 2, '');

            if ($version === 'v1' && hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    private function tolerance(): int
    {
        return max(1, min(HmacTimestampSignature::MAX_TOLERANCE_SECONDS, Config::integer('mail-log.webhook_tolerance_seconds', HmacTimestampSignature::DEFAULT_TOLERANCE_SECONDS)));
    }
}
