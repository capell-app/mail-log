<?php

declare(strict_types=1);

namespace Capell\MailLog\Models;

use Capell\Core\Support\TableName;
use Capell\MailLog\Enums\MailLogRecipientKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Config;
use Override;
use UnexpectedValueException;

/**
 * One recipient of a logged message, kept only as a keyed hash of the normalised address.
 *
 * @property int $id
 * @property int $mail_log_entry_id
 * @property MailLogRecipientKind $kind
 * @property string $recipient_hash
 * @property-read MailLogEntry $entry
 */
final class MailLogRecipient extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    /**
     * Keyed hash of an address, normalised so case and surrounding whitespace never split one person's mail.
     */
    public static function hashAddress(mixed $address): ?string
    {
        if (! is_string($address) || trim($address) === '') {
            return null;
        }

        $secret = config('mail-log.hash_secret') ?: config('app.key');

        if (! is_string($secret) || $secret === '') {
            throw new UnexpectedValueException('Mail log hashing requires a string secret.');
        }

        return hash_hmac('sha256', 'recipient:' . mb_strtolower(trim($address)), $secret);
    }

    #[Override]
    public function getTable(): string
    {
        return TableName::resolve(Config::string('mail-log.recipients_table_name', 'mail_log_recipients'));
    }

    /**
     * @return BelongsTo<MailLogEntry, $this>
     */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(MailLogEntry::class, 'mail_log_entry_id');
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'kind' => MailLogRecipientKind::class,
        ];
    }
}
