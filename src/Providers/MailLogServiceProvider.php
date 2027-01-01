<?php

declare(strict_types=1);

namespace Capell\MailLog\Providers;

use Capell\Admin\Data\Extensions\ExtensionManagementSurfaceData;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Support\Notifications\AdminNotificationGroupRegistry;
use Capell\Core\Actions\Install\RegisterProviderCommandsInCurrentProcessAction;
use Capell\Core\Contracts\Messaging\OutboundMessageCatalogue;
use Capell\Core\Events\InstalledRuntimeRefreshed;
use Capell\Core\Events\PackageInstalled;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Core\Support\Privacy\PrivacySubjectRegistry;
use Capell\Core\Support\TableName;
use Capell\MailLog\Actions\MarkUnconfirmedMailFailedAction;
use Capell\MailLog\Actions\SyncOutboundMessageCatalogueAction;
use Capell\MailLog\Catalogue\EloquentOutboundMessageCatalogue;
use Capell\MailLog\Console\Commands\DiscoverOutboundMessagesCommand;
use Capell\MailLog\Console\Commands\EvaluateOutboundMessageHealthCommand;
use Capell\MailLog\Console\Commands\PruneMailLogCommand;
use Capell\MailLog\Console\Commands\UpdateOutboundMessageBaselinesCommand;
use Capell\MailLog\Contracts\RecipientSuppressionList;
use Capell\MailLog\Filament\Settings\MailLogSettingsSchema;
use Capell\MailLog\Listeners\ApplyEngagementTrackingListener;
use Capell\MailLog\Listeners\CaptureOutboundNotificationListener;
use Capell\MailLog\Listeners\CloseUnconfirmedMailListener;
use Capell\MailLog\Listeners\RecordSendingMailListener;
use Capell\MailLog\Listeners\RecordSentMailListener;
use Capell\MailLog\Listeners\SkipSuppressedRecipientsListener;
use Capell\MailLog\Mail\FallbackMailTransport;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\MailLogRecipient;
use Capell\MailLog\Models\MailSuppression;
use Capell\MailLog\Models\OutboundHeldMessage;
use Capell\MailLog\Models\OutboundMessageBreaker;
use Capell\MailLog\Models\OutboundMessageSource;
use Capell\MailLog\Policies\MailLogEntryPolicy;
use Capell\MailLog\Policies\OutboundHeldMessagePolicy;
use Capell\MailLog\Policies\OutboundMessageSourcePolicy;
use Capell\MailLog\Settings\MailLogSettings;
use Capell\MailLog\Support\Breaker\NotificationMailTokens;
use Capell\MailLog\Support\Breaker\OutboundMessageCircuitBreaker;
use Capell\MailLog\Support\Breaker\OutboundMessageRateCounter;
use Capell\MailLog\Support\CompositeSuppressionList;
use Capell\MailLog\Support\Health\OutboundMessageHealthWindow;
use Capell\MailLog\Support\InFlightMailRegistry;
use Capell\MailLog\Support\MailLogAdministrators;
use Capell\MailLog\Support\MailLogSuppressionList;
use Capell\MailLog\Support\OutboundMessageOriginTracker;
use Capell\MailLog\Support\Privacy\MailLogPrivacyContributor;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler as ExceptionHandlerContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\MailManager;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Override;
use Spatie\LaravelPackageTools\Package;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;
use WeakMap;

/**
 * Records every message sent through Laravel's mailer once the package is installed. Nothing is
 * listened to, routed or scheduled before installation.
 */
final class MailLogServiceProvider extends AbstractPackageServiceProvider
{
    public static string $name = 'capell-mail-log';

    public static string $packageName = 'capell-app/mail-log';

    /** @var WeakMap<Handler, true>|null */
    private ?WeakMap $reporterHandlers = null;

    #[Override]
    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasConfigFile('mail-log')
            ->hasTranslations()
            ->hasViews(self::$name)
            ->hasMigrations([
                '2026_11_22_000001_create_mail_log_tables',
                '2026_11_23_000001_create_outbound_message_sources_table',
                '2026_11_23_000100_add_provider_events_and_suppressions',
                '2026_11_23_000002_create_outbound_message_breaker_tables',
                '2026_11_24_000001_add_fallback_columns_to_mail_log_entries',
                '2026_11_24_000100_add_source_health_monitoring',
                '2026_11_25_000001_add_recipient_hashes_to_held_messages',
                '2026_12_30_000010_index_the_columns_mail_log_looks_up',
                '2026_12_31_000010_keep_who_lifted_a_block',
            ]);
    }

    #[Override]
    public function registeringPackage(): void
    {
        parent::registeringPackage();

        $this->app->scoped(InFlightMailRegistry::class);
        $this->app->tag([MailLogSuppressionList::class], RecipientSuppressionList::TAG);
        $this->app->singleton(RecipientSuppressionList::class, static fn (Application $app): RecipientSuppressionList => new CompositeSuppressionList($app->tagged(RecipientSuppressionList::TAG)));
        $this->app->singleton(OutboundMessageOriginTracker::class);
        $this->app->singleton(OutboundMessageCatalogue::class, EloquentOutboundMessageCatalogue::class);
        $this->app->singleton(OutboundMessageRateCounter::class);
        $this->app->scoped(OutboundMessageCircuitBreaker::class);
        $this->app->scoped(NotificationMailTokens::class);
        $this->app->scoped(OutboundMessageHealthWindow::class);
        $this->app->register(AdminServiceProvider::class);
    }

    #[Override]
    protected function bootInstalledRuntime(): void
    {
        if ($this->app->runningInConsole()) {
            RegisterProviderCommandsInCurrentProcessAction::run(function (): void {
                $this->commands([PruneMailLogCommand::class, DiscoverOutboundMessagesCommand::class, UpdateOutboundMessageBaselinesCommand::class, EvaluateOutboundMessageHealthCommand::class]);
            });
        }

        $this->loadRoutesFrom(dirname(__DIR__, 2) . '/routes/webhooks.php');

        $this
            ->registerModels()
            ->registerPolicies()
            ->registerSettings()
            ->registerPrivacyContributors()
            ->registerProtectedTables()
            ->registerHealthNotificationGroup()
            ->registerMailListeners()
            ->registerFallbackMailDriver()
            ->registerPurgeSchedule();
    }

    private function registerModels(): self
    {
        $this->surface()->models([MailLogEntry::class, MailLogRecipient::class, OutboundMessageSource::class, MailSuppression::class, OutboundHeldMessage::class, OutboundMessageBreaker::class]);

        return $this;
    }

    /**
     * Health alerts go to the administrators who subscribed to this group in their notification preferences,
     * defaulting to everyone allowed to read the mail log.
     */
    private function registerHealthNotificationGroup(): self
    {
        $this->app->booted(function (): void {
            $this->callAfterResolving(AdminNotificationGroupRegistry::class, static function (AdminNotificationGroupRegistry $registry): void {
                $registry->register(
                    key: Config::string('mail-log.health.notification_group', 'mail_log_health_alerts'),
                    label: (string) __('capell-mail-log::package.source_health.notification_group.label'),
                    description: (string) __('capell-mail-log::package.source_health.notification_group.description'),
                    defaultRecipients: static fn (): EloquentCollection => new EloquentCollection(MailLogAdministrators::all()),
                );
            });
        });

        return $this;
    }

    private function registerPolicies(): self
    {
        Gate::policy(MailLogEntry::class, MailLogEntryPolicy::class);
        Gate::policy(OutboundMessageSource::class, OutboundMessageSourcePolicy::class);
        Gate::policy(OutboundHeldMessage::class, OutboundHeldMessagePolicy::class);

        return $this;
    }

    private function registerSettings(): self
    {
        $this->surface()->settingsClass('mail_log', MailLogSettings::class);
        $this->surface()->settingsSchema('mail_log', MailLogSettingsSchema::class);
        CapellAdmin::registerExtensionManagementSurface(ExtensionManagementSurfaceData::settings(
            packageName: self::$packageName,
            label: 'capell-mail-log::cluster.label',
            settingsGroup: 'mail_log',
            icon: 'heroicon-o-envelope',
        ));

        return $this;
    }

    private function registerPrivacyContributors(): self
    {
        $this->app->tag([MailLogPrivacyContributor::class], PrivacySubjectRegistry::EXPORTER_TAG);
        $this->app->tag([MailLogPrivacyContributor::class], PrivacySubjectRegistry::ERASER_TAG);

        return $this;
    }

    private function registerProtectedTables(): self
    {
        CapellCore::registerProtectedTable(static fn (): string => TableName::resolve(Config::string('mail-log.table_name', 'mail_log_entries')));
        CapellCore::registerProtectedTable(static fn (): string => TableName::resolve(Config::string('mail-log.recipients_table_name', 'mail_log_recipients')));
        CapellCore::registerProtectedTable(static fn (): string => TableName::resolve(Config::string('mail-log.sources_table_name', 'outbound_message_sources')));
        CapellCore::registerProtectedTable(static fn (): string => TableName::resolve(Config::string('mail-log.suppressions_table_name', 'mail_log_suppressions')));
        CapellCore::registerProtectedTable(static fn (): string => TableName::resolve(Config::string('mail-log.held_messages_table_name', 'outbound_held_messages')));
        CapellCore::registerProtectedTable(static fn (): string => TableName::resolve(Config::string('mail-log.breakers_table_name', 'outbound_message_breakers')));

        return $this;
    }

    private function registerMailListeners(): self
    {
        // What was running when a message was sent, for attribution.
        foreach ([JobProcessing::class, JobProcessed::class, JobExceptionOccurred::class, CommandStarting::class, CommandFinished::class] as $event) {
            Event::listen($event, static function (object $payload): void {
                resolve(OutboundMessageOriginTracker::class)->handle($payload);
            });
        }

        Event::listen(MessageSending::class, SkipSuppressedRecipientsListener::class);
        Event::listen(MessageSending::class, ApplyEngagementTrackingListener::class);
        Event::listen(MessageSending::class, RecordSendingMailListener::class);
        Event::listen(NotificationSending::class, CaptureOutboundNotificationListener::class);
        Event::listen(NotificationSent::class, CaptureOutboundNotificationListener::class);
        Event::listen(NotificationFailed::class, CaptureOutboundNotificationListener::class);

        // Installing or enabling any package can add messages; list them straight away. A package that was on already
        // starts with every request and command, and reading all installed code each time would cost 40 MB for nothing.
        Event::listen([PackageInstalled::class, InstalledRuntimeRefreshed::class], static function (object $event): void {
            if ($event instanceof InstalledRuntimeRefreshed && $event->applicationStarting) {
                return;
            }

            try {
                SyncOutboundMessageCatalogueAction::run();
            } catch (Throwable $throwable) {
                Log::warning('Mail log could not refresh the message catalogue.', ['exception' => $throwable::class]);
            }
        });
        Event::listen(MessageSent::class, RecordSentMailListener::class);
        Event::listen(JobProcessing::class, CloseUnconfirmedMailListener::class);
        Event::listen(JobExceptionOccurred::class, CloseUnconfirmedMailListener::class);
        Event::listen(JobProcessed::class, CloseUnconfirmedMailListener::class);

        // A message sent outside a queued job that never reached the provider is closed when the
        // request or command ends, or as soon as its transport exception is reported.
        $this->app->terminating(static function (): void {
            try {
                MarkUnconfirmedMailFailedAction::run();
            } catch (Throwable) {
                // The clean-up fails it later; terminating must not throw.
            }
        });

        $this->reporterHandlers ??= new WeakMap;
        $this->callAfterResolving(ExceptionHandlerContract::class, fn (ExceptionHandlerContract $handler): null => $this->registerTransportFailureReporter($handler));

        return $this;
    }

    private function registerTransportFailureReporter(ExceptionHandlerContract $handler): null
    {
        if (! $handler instanceof Handler || ! $this->reporterHandlers instanceof WeakMap || isset($this->reporterHandlers[$handler])) {
            return null;
        }

        $this->reporterHandlers[$handler] = true;

        $handler->reportable(static function (TransportExceptionInterface $exception): void {
            try {
                MarkUnconfirmedMailFailedAction::run($exception);
            } catch (Throwable) {
                // Reporting continues whatever happens here.
            }
        });

        return null;
    }

    /**
     * Adds the `capell-fallback` mail driver. A mailer in config/mail.php that uses it names its
     * `primary` mailer and, optionally, a `fallback` mailer, both ordinary Laravel mailers.
     */
    private function registerFallbackMailDriver(): self
    {
        // Registered once the mail manager exists, never by resolving it here: resolving the manager
        // while providers boot would run every package's after-resolving hook before the database is ready.
        $this->callAfterResolving('mail.manager', static function (MailManager $manager): void {
            $manager->extend('capell-fallback', static function (array $config): FallbackMailTransport {
                $primary = is_string($config['primary'] ?? null) ? $config['primary'] : '';
                $fallback = is_string($config['fallback'] ?? null) && $config['fallback'] !== '' ? $config['fallback'] : null;

                if ($primary === '') {
                    throw new InvalidArgumentException('The capell-fallback mailer needs a "primary" mailer name.');
                }

                return new FallbackMailTransport(
                    Mail::mailer($primary)->getSymfonyTransport(),
                    $primary,
                    $fallback === null ? null : Mail::mailer($fallback)->getSymfonyTransport(),
                    $fallback,
                );
            });
        });

        return $this;
    }

    private function registerPurgeSchedule(): self
    {
        return $this->registerSchedule(static function (Schedule $schedule): void {
            $schedule->command('capell:mail-log-prune')
                ->withoutOverlapping()
                ->onOneServer()
                ->daily();

            // An upgrade through Composer fires no Capell event, so the catalogue is refreshed daily as well.
            $schedule->command('capell:mail-log-discover')
                ->withoutOverlapping()
                ->onOneServer()
                ->daily();

            // The circuit breaker measures spikes against each source's usual hourly rate.
            $schedule->command('capell:mail-log-breaker-baselines')
                ->withoutOverlapping()
                ->onOneServer()
                ->hourly();

            // Each source's bounce, complaint and failure rates, and whether it has gone quiet, are checked hourly.
            $schedule->command('capell:mail-log-health')
                ->withoutOverlapping()
                ->onOneServer()
                ->hourly();
        });
    }
}
