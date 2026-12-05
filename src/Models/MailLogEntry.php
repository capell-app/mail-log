<?php

declare(strict_types=1);

namespace Capell\MailLog\Models;

use Capell\Core\Support\TableName;
use Capell\MailLog\Enums\MailLogStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Config;
use Override;

/**
 * One outgoing message. Holds no body, no attachment and no readable address.
 *
 * @property int $id
 * @property string $uuid
 * @property string|null $mailer
 * @property string|null $mailable_class
 * @property string|null $notification_class
 * @property string|null $subject
 * @property int $recipient_count
 * @property MailLogStatus $status
 * @property string|null $provider_message_id
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $delivered_at
 * @property CarbonImmutable|null $bounced_at
 * @property CarbonImmutable|null $complained_at
 * @property CarbonImmutable|null $failed_at
 * @property CarbonImmutable|null $opened_at
 * @property int $open_count
 * @property CarbonImmutable|null $clicked_at
 * @property int $click_count
 * @property string|null $error
 * @property string|null $delivered_mailer
 * @property string|null $fallback_from
 * @property string|null $fallback_reason
 * @property string|null $source_key
 * @property string|null $owning_package
 * @property string|null $origin_type
 * @property string|null $origin_name
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class MailLogEntry extends Model
{
    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    protected $guarded = ['id'];

    #[Override]
    public function getTable(): string
    {
        return TableName::resolve(Config::string('mail-log.table_name', 'mail_log_entries'));
    }

    /**
     * @return HasMany<MailLogRecipient, $this>
     */
    public function recipients(): HasMany
    {
        return $this->hasMany(MailLogRecipient::class, 'mail_log_entry_id');
    }

    /**
     * The class that produced the message, notification first because a notification's mail is
     * built by Laravel's own mailable.
     */
    public function sourceClass(): ?string
    {
        return $this->notification_class ?? $this->mailable_class;
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'status' => MailLogStatus::class,
            'recipient_count' => 'integer',
            'sent_at' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
            'bounced_at' => 'immutable_datetime',
            'complained_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
            'opened_at' => 'immutable_datetime',
            'open_count' => 'integer',
            'clicked_at' => 'immutable_datetime',
            'click_count' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
