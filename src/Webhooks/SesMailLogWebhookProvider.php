<?php

declare(strict_types=1);

namespace Capell\MailLog\Webhooks;

use Capell\Core\Contracts\Webhooks\AcceptsTextPlainJsonWebhooks;
use Capell\Core\Data\Webhooks\InboundWebhookData;
use Capell\Core\Exceptions\InboundWebhookRejectedException;
use Capell\Core\Support\Webhooks\HmacTimestampSignature;
use Capell\MailLog\Data\MailProviderEventData;
use Capell\MailLog\Enums\MailProviderEventType;
use Capell\MailLog\Support\MailErrorText;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Override;
use Throwable;

/**
 * Receives Amazon SES delivery, bounce, complaint, open and click events through an SNS HTTPS
 * subscription.
 *
 * SNS signs each message with a certificate it publishes. The request is refused unless its topic
 * is one of the configured topic ARNs (any AWS account can sign a message to any URL, so the
 * signature alone proves nothing), the certificate URL is an HTTPS `sns.<region>.amazonaws.com`
 * address, the signature over SNS's canonical string verifies against that certificate and the
 * message is not older than the replay window. Core deduplicates on the SNS message id.
 *
 * A subscription confirmation that passes the same checks is confirmed by the handler. The
 * recipient is kept only as a keyed hash; SES's IP address, user agent and link are dropped.
 */
final class SesMailLogWebhookProvider extends AbstractMailProviderWebhookProvider implements AcceptsTextPlainJsonWebhooks
{
    public const string KEY = 'mail-log.ses';

    public const string CONFIRMATION = 'SubscriptionConfirmation';

    private const string SNS_HOST = '/^sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?$/D';

    /** @var array<string, list<string>> */
    private const array SIGNED_FIELDS = [
        'Notification' => ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type'],
        self::CONFIRMATION => ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'],
        'UnsubscribeConfirmation' => ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'],
    ];

    #[Override]
    public function key(): string
    {
        return self::KEY;
    }

    #[Override]
    public function verify(Request $request): InboundWebhookData
    {
        $body = $this->decode($request->getContent());
        $type = is_string($body['Type'] ?? null) ? $body['Type'] : '';

        throw_unless(isset(self::SIGNED_FIELDS[$type]), $this->reject(InboundWebhookRejectedException::REASON_MALFORMED, 'the SNS message type is not recognised'));

        $topic = is_string($body['TopicArn'] ?? null) ? $body['TopicArn'] : '';
        $allowed = array_values(array_filter((array) Config::get('mail-log.ses.topic_arns', []), is_string(...)));

        throw_if($allowed === [], $this->reject(InboundWebhookRejectedException::REASON_SIGNATURE, 'no SNS topic ARN is configured'));
        throw_unless(in_array($topic, $allowed, true), $this->reject(InboundWebhookRejectedException::REASON_SIGNATURE, 'the SNS topic is not one this site subscribed'));

        $this->verifySignature($body, $type);

        $messageId = is_string($body['MessageId'] ?? null) ? $body['MessageId'] : '';
        $sentAt = $this->time($body['Timestamp'] ?? null);

        throw_if($messageId === '', $this->reject(InboundWebhookRejectedException::REASON_MALFORMED, 'the SNS message id is missing'));
        throw_if(abs(time() - $sentAt->getTimestamp()) > $this->tolerance(), $this->reject(InboundWebhookRejectedException::REASON_TIMESTAMP, 'the SNS message is outside the replay window'));

        if ($type !== 'Notification') {
            $url = is_string($body['SubscribeURL'] ?? null) ? $body['SubscribeURL'] : '';

            return new InboundWebhookData(
                eventId: 'ses:' . $messageId,
                type: $type === self::CONFIRMATION && $this->isSnsUrl($url) ? self::CONFIRMATION : 'ignored.' . $type,
                occurredAt: $sentAt,
                payload: ['subscribe_url' => $url],
                subject: 'subscription',
            );
        }

        return $this->notification($body, $messageId, $sentAt);
    }

    #[Override]
    public function handlerFor(string $type): ?string
    {
        return $type === self::CONFIRMATION ? SesSubscriptionConfirmationHandler::class : parent::handlerFor($type);
    }

    public function isSnsUrl(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts)
            && ($parts['scheme'] ?? null) === 'https'
            && is_string($parts['host'] ?? null)
            && preg_match(self::SNS_HOST, $parts['host']) === 1
            && ! isset($parts['user'])
            && ! isset($parts['port']);
    }

    private function tolerance(): int
    {
        return max(1, min(HmacTimestampSignature::MAX_TOLERANCE_SECONDS, Config::integer('mail-log.ses.webhook_tolerance_seconds', HmacTimestampSignature::MAX_TOLERANCE_SECONDS)));
    }

    /**
     * @param  array<array-key, mixed>  $body
     */
    private function notification(array $body, string $messageId, CarbonImmutable $sentAt): InboundWebhookData
    {
        $message = is_string($body['Message'] ?? null) ? $this->decode($body['Message']) : [];
        $name = $message['eventType'] ?? $message['notificationType'] ?? null;
        $name = is_string($name) ? $name : '';
        $mail = is_array($message['mail'] ?? null) ? $message['mail'] : [];

        throw_if($name === '', $this->reject(InboundWebhookRejectedException::REASON_MALFORMED, 'the SES event type is missing'));

        $bounce = is_array($message['bounce'] ?? null) ? $message['bounce'] : [];
        $complaint = is_array($message['complaint'] ?? null) ? $message['complaint'] : [];
        $delivery = is_array($message['delivery'] ?? null) ? $message['delivery'] : [];

        $type = match ($name) {
            'Delivery' => MailProviderEventType::Delivered,
            'Bounce' => MailProviderEventType::Bounced,
            'Complaint' => MailProviderEventType::Complained,
            'Open' => MailProviderEventType::Opened,
            'Click' => MailProviderEventType::Clicked,
            default => null,
        };

        $addresses = match ($type) {
            MailProviderEventType::Bounced => $this->emailAddresses($bounce['bouncedRecipients'] ?? []),
            MailProviderEventType::Complained => $this->emailAddresses($complaint['complainedRecipients'] ?? []),
            MailProviderEventType::Delivered => is_array($delivery['recipients'] ?? null) ? $delivery['recipients'] : [],
            default => is_array($mail['destination'] ?? null) ? $mail['destination'] : [],
        };

        $detail = match ($type) {
            MailProviderEventType::Bounced => $bounce,
            MailProviderEventType::Complained => $complaint,
            MailProviderEventType::Delivered => $delivery,
            default => is_array($message[strtolower($name)] ?? null) ? $message[strtolower($name)] : [],
        };

        $bounceType = $type === MailProviderEventType::Bounced && is_string($bounce['bounceType'] ?? null) ? $bounce['bounceType'] : null;
        $subType = $type === MailProviderEventType::Bounced && is_string($bounce['bounceSubType'] ?? null) ? $bounce['bounceSubType'] : null;
        $bounced = is_array($bounce['bouncedRecipients'] ?? null) ? $bounce['bouncedRecipients'] : [];
        $first = is_array($bounced[0] ?? null) ? $bounced[0] : [];
        $diagnostic = is_string($first['diagnosticCode'] ?? null) ? $first['diagnosticCode'] : null;

        $event = new MailProviderEventData(
            provider: 'ses',
            type: $type ?? MailProviderEventType::Delivered,
            messageId: $this->messageId($mail['messageId'] ?? null),
            occurredAt: $this->time($detail['timestamp'] ?? $mail['timestamp'] ?? $sentAt->toIso8601String()),
            permanent: $bounceType === 'Permanent',
            bounceType: $bounceType === null ? null : trim($bounceType . ' ' . ($subType ?? '')),
            description: $diagnostic === null ? null : mb_substr(MailErrorText::sanitise($diagnostic), 0, self::DESCRIPTION_LENGTH),
            recipientHashes: $this->hashes($addresses),
        );

        return $this->inbound('ses:' . $messageId, $type instanceof MailProviderEventType ? $type->value : 'ignored.' . $name, $event);
    }

    /**
     * @return list<mixed>
     */
    private function emailAddresses(mixed $recipients): array
    {
        return is_array($recipients)
            ? array_values(array_map(static fn (mixed $recipient): mixed => is_array($recipient) ? ($recipient['emailAddress'] ?? null) : null, $recipients))
            : [];
    }

    /**
     * @param  array<array-key, mixed>  $body
     */
    private function verifySignature(array $body, string $type): void
    {
        $version = $body['SignatureVersion'] ?? null;
        $signature = is_string($body['Signature'] ?? null) ? base64_decode($body['Signature'], true) : false;
        $url = is_string($body['SigningCertURL'] ?? null) ? $body['SigningCertURL'] : '';
        $algorithm = match ($version) {
            '1' => OPENSSL_ALGO_SHA1,
            '2' => OPENSSL_ALGO_SHA256,
            default => null,
        };

        throw_if($algorithm === null || $signature === false || $signature === '', $this->reject(InboundWebhookRejectedException::REASON_MALFORMED, 'the SNS signature is missing or malformed'));
        throw_unless($this->isSnsUrl($url) && str_ends_with((string) parse_url($url, PHP_URL_PATH), '.pem'), $this->reject(InboundWebhookRejectedException::REASON_SIGNATURE, 'the SNS certificate URL is not an Amazon SNS address'));

        $string = '';

        foreach (self::SIGNED_FIELDS[$type] as $field) {
            if (isset($body[$field]) && is_string($body[$field])) {
                $string .= $field . "\n" . $body[$field] . "\n";
            }
        }

        $certificate = $this->certificate($url);

        throw_unless(openssl_verify($string, $signature, $certificate, $algorithm) === 1, $this->reject(InboundWebhookRejectedException::REASON_SIGNATURE, 'the SNS signature does not verify'));
    }

    private function certificate(string $url): string
    {
        return Cache::remember('mail-log.ses.certificate.' . hash('sha256', $url), now()->addDay(), function () use ($url): string {
            try {
                $response = Http::timeout(5)->withoutRedirecting()->get($url);
            } catch (Throwable) {
                throw $this->reject(InboundWebhookRejectedException::REASON_SIGNATURE, 'the SNS certificate could not be fetched');
            }

            $pem = $response->successful() ? $response->body() : '';

            throw_unless(str_contains($pem, '-----BEGIN CERTIFICATE-----'), $this->reject(InboundWebhookRejectedException::REASON_SIGNATURE, 'the SNS certificate is not a certificate'));

            return $pem;
        });
    }
}
