<?php

declare(strict_types=1);

namespace Capell\MailLog\Webhooks;

use Capell\Core\Contracts\Webhooks\InboundWebhookProvider;
use Capell\Core\Data\Webhooks\InboundWebhookData;
use Capell\Core\Exceptions\InboundWebhookRejectedException;
use Capell\MailLog\Data\PostmarkMailEventData;
use Capell\MailLog\Models\MailLogRecipient;
use Capell\MailLog\Support\MailErrorText;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use JsonException;
use Override;
use Throwable;

/**
 * Receives Postmark's delivery, bounce and spam-complaint webhooks through Core's receiver.
 *
 * Postmark signs nothing and sends no timestamp; it authenticates a webhook only with the
 * Basic-auth credentials configured on it. The request is refused (a bare 400, with nothing
 * written) unless both configured credentials are set and match, compared in constant time.
 * Replay protection is Core's deduplication on the event id, and every effect is idempotent.
 *
 * Only the record type, Postmark's message id, the event time, the recipient's keyed hash and, for a
 * bounce, its type and description are kept. Opens and clicks keep nothing else: no IP address, user
 * agent, location or link. The recipient's address, the raw SMTP details and any message content
 * Postmark includes are dropped before Core stores the event.
 */
final class PostmarkMailLogWebhookProvider implements InboundWebhookProvider
{
    public const string KEY = 'mail-log.postmark';

    private const int DESCRIPTION_LENGTH = 300;

    #[Override]
    public function key(): string
    {
        return self::KEY;
    }

    #[Override]
    public function verify(Request $request): InboundWebhookData
    {
        throw_unless($this->authenticated($request), InboundWebhookRejectedException::because(InboundWebhookRejectedException::REASON_SIGNATURE, 'the Postmark webhook credentials did not match'));

        try {
            $body = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw InboundWebhookRejectedException::because(InboundWebhookRejectedException::REASON_MALFORMED, 'the body is not valid JSON');
        }

        throw_unless(is_array($body), InboundWebhookRejectedException::because(InboundWebhookRejectedException::REASON_MALFORMED, 'the body is not a JSON object'));

        $recordType = $this->string($body, 'RecordType');
        $messageId = $this->string($body, 'MessageID');

        throw_if($recordType === null || $messageId === null, InboundWebhookRejectedException::because(InboundWebhookRejectedException::REASON_MALFORMED, 'the record type or message id is missing'));

        $event = new PostmarkMailEventData(
            recordType: $recordType,
            messageId: mb_substr($messageId, 0, 191),
            occurredAt: $this->occurredAt($body, $recordType),
            bounceType: $recordType === PostmarkMailEventData::BOUNCE ? $this->string($body, 'Type') : null,
            inactive: ($body['Inactive'] ?? false) === true,
            description: $recordType === PostmarkMailEventData::BOUNCE ? $this->description($body) : null,
            recipientHash: MailLogRecipient::hashAddress($recordType === PostmarkMailEventData::DELIVERY || $recordType === PostmarkMailEventData::OPEN || $recordType === PostmarkMailEventData::CLICK ? ($body['Recipient'] ?? null) : ($body['Email'] ?? null)),
        );

        return new InboundWebhookData(
            eventId: $this->eventId($body, $event),
            type: $recordType,
            occurredAt: $event->occurredAt,
            payload: $event->toPayload(),
            subject: 'message:' . $event->messageId,
        );
    }

    #[Override]
    public function handlerFor(string $type): ?string
    {
        return in_array($type, PostmarkMailEventData::HANDLED, true) ? PostmarkMailLogWebhookHandler::class : null;
    }

    private function authenticated(Request $request): bool
    {
        $username = Config::get('mail-log.postmark.webhook_username');
        $password = Config::get('mail-log.postmark.webhook_password');
        $givenUsername = $request->getUser();
        $givenPassword = $request->getPassword();

        return is_string($username) && $username !== ''
            && is_string($password) && $password !== ''
            && is_string($givenUsername) && is_string($givenPassword)
            && hash_equals($username, $givenUsername)
            && hash_equals($password, $givenPassword);
    }

    /**
     * Bounces and complaints carry Postmark's own id. A delivery has none, and Postmark reports one
     * delivery per message, so the message id identifies it.
     *
     * @param  array<array-key, mixed>  $body
     */
    private function eventId(array $body, PostmarkMailEventData $event): string
    {
        $id = $body['ID'] ?? null;
        $suffix = (is_int($id) || (is_string($id) && $id !== '')) ? (string) $id : $event->messageId;

        // An open or click has no id and a message can be opened many times, so each is told apart by when it happened and, for a click, which link.
        if ($event->recordType === PostmarkMailEventData::OPEN || $event->recordType === PostmarkMailEventData::CLICK) {
            $suffix = substr(hash('sha256', $event->messageId . '|' . $event->occurredAt->toIso8601String() . '|' . (is_string($body['OriginalLink'] ?? null) ? $body['OriginalLink'] : '')), 0, 40);
        }

        return mb_substr(mb_strtolower($event->recordType) . ':' . $suffix, 0, InboundWebhookData::MAX_IDENTIFIER_LENGTH);
    }

    /**
     * @param  array<array-key, mixed>  $body
     */
    private function occurredAt(array $body, string $recordType): CarbonImmutable
    {
        $value = match ($recordType) {
            PostmarkMailEventData::DELIVERY => $body['DeliveredAt'] ?? null,
            PostmarkMailEventData::OPEN, PostmarkMailEventData::CLICK => $body['ReceivedAt'] ?? null,
            default => $body['BouncedAt'] ?? null,
        };

        if (! is_string($value) || $value === '') {
            return CarbonImmutable::now();
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            throw InboundWebhookRejectedException::because(InboundWebhookRejectedException::REASON_MALFORMED, 'the event time is not a date');
        }
    }

    /**
     * @param  array<array-key, mixed>  $body
     */
    private function description(array $body): ?string
    {
        $description = $this->string($body, 'Description');

        return $description === null ? null : mb_substr(MailErrorText::sanitise($description), 0, self::DESCRIPTION_LENGTH);
    }

    /**
     * @param  array<array-key, mixed>  $body
     */
    private function string(array $body, string $key): ?string
    {
        $value = $body[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
