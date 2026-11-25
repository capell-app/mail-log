<?php

declare(strict_types=1);

namespace Capell\MailLog\Models;

use Capell\Core\Support\TableName;
use Capell\MailLog\Enums\OutboundMessageHoldReason;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Config;
use Override;

/**
 * One tripped breaker: a source whose messages are being held, or `*`, the pause on every
 * outbound message except sign-in and security mail. A row exists only while it is tripped.
 *
 * @property int $id
 * @property string $scope_key
 * @property OutboundMessageHoldReason $reason
 * @property int|null $tripped_by
 * @property CarbonImmutable $tripped_at
 */
final class OutboundMessageBreaker extends Model
{
    public const string GLOBAL_SCOPE = '*';

    protected $guarded = ['id'];

    #[Override]
    public function getTable(): string
    {
        return TableName::resolve(Config::string('mail-log.breakers_table_name', 'outbound_message_breakers'));
    }

    public function isGlobal(): bool
    {
        return $this->scope_key === self::GLOBAL_SCOPE;
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'reason' => OutboundMessageHoldReason::class,
            'tripped_by' => 'integer',
            'tripped_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
