<?php

declare(strict_types=1);

namespace Capell\MailLog\Settings;

use Capell\Core\Contracts\SettingsContract;
use Capell\MailLog\Filament\Settings\MailLogSettingsSchema;
use Spatie\LaravelSettings\Settings;

final class MailLogSettings extends Settings implements SettingsContract
{
    public bool $enabled = true;

    public int $retention_days = 90;

    public ?string $last_purged_at = null;

    public static function group(): string
    {
        return 'mail_log';
    }

    public static function schema(): string
    {
        return MailLogSettingsSchema::class;
    }
}
