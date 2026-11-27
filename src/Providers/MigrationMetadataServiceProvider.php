<?php

declare(strict_types=1);

namespace Capell\MailLog\Providers;

use Capell\Core\Support\Migration\MigrationRootRegistry;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;
use Override;

final class MigrationMetadataServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/mail-log.php', 'mail-log');
        // The health check runs for a present but uninstalled package, before the runtime provider loads these.
        $this->loadTranslationsFrom(__DIR__ . '/../../resources/lang', 'capell-mail-log');

        $this->callAfterResolving(MigrationRootRegistry::class, static function (MigrationRootRegistry $registry): void {
            $registry->register('capell-app/mail-log', __DIR__ . '/../../database/migrations', [
                '2026_11_22_000001_create_mail_log_tables' => Config::string('mail-log.table_name', 'mail_log_entries'),
                '2026_11_23_000001_create_outbound_message_sources_table' => Config::string('mail-log.sources_table_name', 'outbound_message_sources'),
                '2026_11_23_000100_add_provider_events_and_suppressions' => Config::string('mail-log.suppressions_table_name', 'mail_log_suppressions'),
            ]);
        });
    }
}
