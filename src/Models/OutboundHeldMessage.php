<?php

declare(strict_types=1);

namespace Capell\MailLog\Models;

use Capell\Core\Support\TableName;
use Capell\MailLog\Casts\EncryptedHeldPayload;
use Capell\MailLog\Enums\HeldOutboundMessageStatus;
use Capell\MailLog\Enums\OutboundMessageHoldReason;
use Capell\MailLog\Support\Breaker\HeldOutboundMessagePayload;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Config;
use Override;

/**
 * A message the circuit breaker kept back before its transport. The payload is the encrypted,
 * serialised message; it is never shown in the admin and is cleared once a decision is made.
 *
 * @property int $id
 * @property string $source_key
 * @property string|null $channel
 * @property OutboundMessageHoldReason $reason
 * @property HeldOutboundMessageStatus $status
 * @property HeldOutboundMessagePayload|null $payload
 * @property list<string>|null $recipient_hashes
 * @property CarbonImmutable $held_at
 * @property CarbonImmutable|null $decided_at
 * @property int|null $decided_by
 */
final class OutboundHeldMessage extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['payload', 'recipient_hashes'];

    #[Override]
    public function getTable(): string
    {
        return TableName::resolve(Config::string('mail-log.held_messages_table_name', 'outbound_held_messages'));
    }

    public function isReleasable(): bool
    {
        // The raw column, so listing held messages never decrypts their content.
        return $this->status === HeldOutboundMessageStatus::Held && $this->getRawOriginal('payload') !== null;
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'reason' => OutboundMessageHoldReason::class,
            'status' => HeldOutboundMessageStatus::class,
            'payload' => EncryptedHeldPayload::class,
            'recipient_hashes' => 'array',
            'decided_by' => 'integer',
            'held_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
