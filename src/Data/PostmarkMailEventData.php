<?php

declare(strict_types=1);

namespace Capell\MailLog\Data;

use Capell\MailLog\Enums\MailProviderEventType;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The parts of a Postmark webhook the log acts on. Built from the verified body and stored as
 * Core's webhook payload, so the recipient's address, the bounce's raw SMTP details and any
 * message content Postmark includes are never persisted.
 */
final readonly class PostmarkMailEventData
{
    public const string DELIVERY = 'Delivery';

    public const string BOUNCE = 'Bounce';

    public const string SPAM_COMPLAINT = 'SpamComplaint';

    public const string OPEN = 'Open';

    public const string CLICK = 'Click';

    public const array HANDLED = [self::DELIVERY, self::BOUNCE, self::SPAM_COMPLAINT, self::OPEN, self::CLICK];

    /** Postmark bounce types that mean the address will never accept mail. */
    public const array PERMANENT_BOUNCE_TYPES = ['HardBounce', 'BadEmailAddress'];

    public function __construct(
        public string $recordType,
        public string $messageId,
        public CarbonImmutable $occurredAt,
        public ?string $bounceType = null,
        public bool $inactive = false,
        public ?string $description = null,
        public ?string $recipientHash = null,
    ) {}

    /**
     * @param  array<array-key, mixed>  $payload
     */
    public static function fromStoredPayload(array $payload): self
    {
        $recordType = $payload['record_type'] ?? null;
        $messageId = $payload['message_id'] ?? null;
        $occurredAt = $payload['occurred_at'] ?? null;

        throw_unless(is_string($recordType) && is_string($messageId) && is_string($occurredAt), InvalidArgumentException::class, 'The stored Postmark mail event is incomplete.');

        return new self(
            recordType: $recordType,
            messageId: $messageId,
            occurredAt: CarbonImmutable::parse($occurredAt),
            bounceType: is_string($payload['bounce_type'] ?? null) ? $payload['bounce_type'] : null,
            inactive: ($payload['inactive'] ?? false) === true,
            description: is_string($payload['description'] ?? null) ? $payload['description'] : null,
            recipientHash: is_string($payload['recipient_hash'] ?? null) ? $payload['recipient_hash'] : null,
        );
    }

    /**
     * @return array{record_type: string, message_id: string, occurred_at: string, bounce_type: string|null, inactive: bool, description: string|null, recipient_hash: string|null}
     */
    public function toPayload(): array
    {
        return [
            'record_type' => $this->recordType,
            'message_id' => $this->messageId,
            'occurred_at' => $this->occurredAt->toIso8601String(),
            'bounce_type' => $this->bounceType,
            'inactive' => $this->inactive,
            'description' => $this->description,
            'recipient_hash' => $this->recipientHash,
        ];
    }

    public function toProviderEvent(): MailProviderEventData
    {
        $type = match ($this->recordType) {
            self::DELIVERY => MailProviderEventType::Delivered,
            self::BOUNCE => MailProviderEventType::Bounced,
            self::OPEN => MailProviderEventType::Opened,
            self::CLICK => MailProviderEventType::Clicked,
            default => MailProviderEventType::Complained,
        };

        return new MailProviderEventData(
            provider: 'postmark',
            type: $type,
            messageId: $this->messageId,
            occurredAt: $this->occurredAt,
            permanent: in_array($this->bounceType, self::PERMANENT_BOUNCE_TYPES, true),
            bounceType: $this->bounceType,
            description: $this->description,
            inactive: $this->inactive,
            recipientHashes: $this->recipientHash === null ? [] : [$this->recipientHash],
        );
    }
}
