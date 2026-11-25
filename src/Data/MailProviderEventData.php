<?php

declare(strict_types=1);

namespace Capell\MailLog\Data;

use Capell\MailLog\Enums\MailProviderEventType;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * What the log keeps of a provider webhook once it is verified: the event, the provider's message
 * id, when it happened and the keyed hash of each recipient it names. Addresses, IP addresses,
 * user agents, locations and link targets are dropped before Core stores the event.
 */
final readonly class MailProviderEventData
{
    /**
     * @param  list<string>  $recipientHashes
     */
    public function __construct(
        public string $provider,
        public MailProviderEventType $type,
        public string $messageId,
        public CarbonImmutable $occurredAt,
        public bool $permanent = false,
        public ?string $bounceType = null,
        public ?string $description = null,
        public bool $inactive = false,
        public array $recipientHashes = [],
    ) {}

    /**
     * @param  array<array-key, mixed>  $payload
     */
    public static function fromStoredPayload(array $payload): self
    {
        $type = is_string($payload['type'] ?? null) ? MailProviderEventType::tryFrom($payload['type']) : null;
        $provider = $payload['provider'] ?? null;
        $messageId = $payload['message_id'] ?? null;
        $occurredAt = $payload['occurred_at'] ?? null;

        throw_unless($type instanceof MailProviderEventType && is_string($provider) && is_string($messageId) && is_string($occurredAt), InvalidArgumentException::class, 'The stored mail provider event is incomplete.');

        $hashes = is_array($payload['recipient_hashes'] ?? null)
            ? array_values(array_filter($payload['recipient_hashes'], is_string(...)))
            : [];

        return new self(
            provider: $provider,
            type: $type,
            messageId: $messageId,
            occurredAt: CarbonImmutable::parse($occurredAt),
            permanent: ($payload['permanent'] ?? false) === true,
            bounceType: is_string($payload['bounce_type'] ?? null) ? $payload['bounce_type'] : null,
            description: is_string($payload['description'] ?? null) ? $payload['description'] : null,
            inactive: ($payload['inactive'] ?? false) === true,
            recipientHashes: $hashes,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'provider' => $this->provider,
            'type' => $this->type->value,
            'message_id' => $this->messageId,
            'occurred_at' => $this->occurredAt->toIso8601String(),
            'permanent' => $this->permanent,
            'bounce_type' => $this->bounceType,
            'description' => $this->description,
            'inactive' => $this->inactive,
            'recipient_hashes' => $this->recipientHashes,
        ];
    }
}
