<?php

declare(strict_types=1);

namespace Capell\MailLog\Models;

use Capell\Core\Support\TableName;
use Capell\MailLog\Enums\MailSuppressionReason;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Config;
use Override;

/**
 * A recipient that sending skips, held only as the keyed hash Mail Log keeps for every recipient.
 *
 * @property int $id
 * @property string $recipient_hash
 * @property MailSuppressionReason $reason
 * @property string|null $provider
 * @property string|null $source_key
 * @property CarbonImmutable $suppressed_at
 * @property CarbonImmutable|null $released_at
 */
final class MailSuppression extends Model
{
    protected $guarded = ['id'];

    #[Override]
    public function getTable(): string
    {
        return TableName::resolve(Config::string('mail-log.suppressions_table_name', 'mail_log_suppressions'));
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'reason' => MailSuppressionReason::class,
            'suppressed_at' => 'immutable_datetime',
            'released_at' => 'immutable_datetime',
        ];
    }
}
