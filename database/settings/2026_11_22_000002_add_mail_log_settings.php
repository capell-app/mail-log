<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        if (! $this->migrator->exists('mail_log.enabled')) {
            $this->migrator->add('mail_log.enabled', true);
        }

        if (! $this->migrator->exists('mail_log.retention_days')) {
            $this->migrator->add('mail_log.retention_days', 90);
        }

        if (! $this->migrator->exists('mail_log.last_purged_at')) {
            $this->migrator->add('mail_log.last_purged_at');
        }
    }
};
