<?php

declare(strict_types=1);

namespace Capell\MailLog\Health;

use Capell\Core\Contracts\Extensions\ChecksExtensionHealth;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\TableName;
use Capell\MailLog\Listeners\RecordSendingMailListener;
use Capell\MailLog\Listeners\RecordSentMailListener;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Providers\MailLogServiceProvider;
use Capell\MailLog\Settings\MailLogSettings;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Override;
use Throwable;

final class MailLogHealthCheck implements ChecksExtensionHealth
{
    /** The daily clean-up is overdue once its last run is older than this. */
    private const int PURGE_OVERDUE_HOURS = 48;

    #[Override]
    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }

    /**
     * @return Collection<int, DoctorCheckResultData>
     */
    public static function runDiagnostics(): Collection
    {
        $check = new self;

        // Without the installed runtime none of the other checks can pass, and the webhook routes are absent, so a
        // configured provider sees a bare 405. Name the missing install instead of six failures that hide it.
        if (! $check->isPackageInstalled()) {
            return collect([$check->installedRuntimeCheck()]);
        }

        return collect([
            $check->installedRuntimeCheck(),
            $check->storageTablesCheck(),
            $check->mailListenersCheck(),
            $check->postmarkWebhookCheck(),
            $check->fallbackCheck(),
            $check->purgeCheck(),
            $check->hashSecretCheck(),
        ]);
    }

    public static function passed(): bool
    {
        return self::runDiagnostics()->every(static fn (DoctorCheckResultData $result): bool => $result->passed);
    }

    public function installedRuntimeCheck(): DoctorCheckResultData
    {
        $installed = $this->isPackageInstalled();

        return $this->result(
            'mail.log.installed',
            $installed,
            __('capell-mail-log::package.health.installed.label'),
            $installed ? __('capell-mail-log::package.health.installed.ready') : __('capell-mail-log::package.health.installed.not_ready'),
            __('capell-mail-log::package.health.installed.remediation', ['package' => MailLogServiceProvider::$packageName]),
        );
    }

    public function isPackageInstalled(): bool
    {
        try {
            return CapellCore::isPackageInstalled(MailLogServiceProvider::$packageName);
        } catch (Throwable) {
            return false;
        }
    }

    public function storageTablesCheck(): DoctorCheckResultData
    {
        $ready = Schema::hasTable(TableName::resolve(Config::string('mail-log.table_name', 'mail_log_entries')))
            && Schema::hasTable(TableName::resolve(Config::string('mail-log.recipients_table_name', 'mail_log_recipients')));

        return $this->result(
            'mail.log.storage.tables',
            $ready,
            __('capell-mail-log::package.health.storage.label'),
            $ready ? __('capell-mail-log::package.health.storage.ready') : __('capell-mail-log::package.health.storage.not_ready'),
            __('capell-mail-log::package.health.storage.remediation'),
        );
    }

    public function mailListenersCheck(): DoctorCheckResultData
    {
        $ready = $this->listens(MessageSending::class, RecordSendingMailListener::class)
            && $this->listens(MessageSent::class, RecordSentMailListener::class);

        return $this->result(
            'mail.log.mail.listeners',
            $ready,
            __('capell-mail-log::package.health.listeners.label'),
            $ready ? __('capell-mail-log::package.health.listeners.ready') : __('capell-mail-log::package.health.listeners.not_ready'),
            __('capell-mail-log::package.health.listeners.remediation'),
        );
    }

    /**
     * Delivery, bounce and complaint outcomes only arrive when the Postmark webhook can authenticate.
     * A site that does not send through Postmark passes.
     */
    public function postmarkWebhookCheck(): DoctorCheckResultData
    {
        $usesPostmark = Config::get(sprintf('mail.mailers.%s.transport', Config::string('mail.default', ''))) === 'postmark';
        $configured = $this->filled('mail-log.postmark.webhook_username') && $this->filled('mail-log.postmark.webhook_password');

        $passed = ! $usesPostmark || $configured;

        return $this->result(
            'mail.log.postmark.webhook',
            $passed,
            __('capell-mail-log::package.health.postmark_webhook.label'),
            match (true) {
                ! $passed => __('capell-mail-log::package.health.postmark_webhook.not_ready'),
                $usesPostmark => __('capell-mail-log::package.health.postmark_webhook.ready'),
                default => __('capell-mail-log::package.health.postmark_webhook.not_used'),
            },
            __('capell-mail-log::package.health.postmark_webhook.remediation'),
            DoctorCheckSeverity::Warning,
        );
    }

    /**
     * A site that does not use a `capell-fallback` mailer passes. One that does must name a primary
     * and a fallback mailer that exist and differ, and a fallback that delivered mail in the last day
     * means the primary mailer is failing.
     */
    public function fallbackCheck(): DoctorCheckResultData
    {
        /** @var array<string, array<string, mixed>> $mailers */
        $mailers = Config::array('mail.mailers', []);
        $fallbackMailers = array_filter($mailers, static fn (array $mailer): bool => ($mailer['transport'] ?? null) === 'capell-fallback');

        if ($fallbackMailers === []) {
            return $this->result(
                'mail.log.fallback',
                true,
                __('capell-mail-log::package.health.fallback.label'),
                __('capell-mail-log::package.health.fallback.not_used'),
                __('capell-mail-log::package.health.fallback.remediation'),
                DoctorCheckSeverity::Warning,
            );
        }

        foreach ($fallbackMailers as $mailer) {
            $primary = $mailer['primary'] ?? null;
            $fallback = $mailer['fallback'] ?? null;

            $valid = is_string($primary) && isset($mailers[$primary])
                && is_string($fallback) && isset($mailers[$fallback])
                && $primary !== $fallback;

            if (! $valid) {
                return $this->result(
                    'mail.log.fallback',
                    false,
                    __('capell-mail-log::package.health.fallback.label'),
                    __('capell-mail-log::package.health.fallback.not_ready'),
                    __('capell-mail-log::package.health.fallback.remediation'),
                    DoctorCheckSeverity::Warning,
                );
            }
        }

        $inUse = $this->usedFallbackRecently();

        return $this->result(
            'mail.log.fallback',
            ! $inUse,
            __('capell-mail-log::package.health.fallback.label'),
            $inUse ? __('capell-mail-log::package.health.fallback.in_use') : __('capell-mail-log::package.health.fallback.ready'),
            __('capell-mail-log::package.health.fallback.remediation'),
            DoctorCheckSeverity::Warning,
        );
    }

    public function purgeCheck(): DoctorCheckResultData
    {
        $lastPurgedAt = $this->lastPurgedAt();
        $hasRows = $this->hasRows();
        $ready = ! $hasRows || ($lastPurgedAt instanceof CarbonImmutable && $lastPurgedAt->greaterThan(now()->subHours(self::PURGE_OVERDUE_HOURS)));

        return $this->result(
            'mail.log.purge',
            $ready,
            __('capell-mail-log::package.health.purge.label'),
            $ready ? __('capell-mail-log::package.health.purge.ready') : __('capell-mail-log::package.health.purge.not_ready'),
            __('capell-mail-log::package.health.purge.remediation'),
            DoctorCheckSeverity::Warning,
        );
    }

    /**
     * Address hashes are keyed with `mail-log.hash_secret`, falling back to the application key. Rotating that key
     * orphans every stored hash, so privacy exports and erasures stop finding earlier mail.
     */
    public function hashSecretCheck(): DoctorCheckResultData
    {
        $secret = Config::get('mail-log.hash_secret');
        $separate = is_string($secret) && $secret !== '' && $secret !== Config::get('app.key');

        return $this->result(
            'mail.log.hash_secret',
            $separate,
            __('capell-mail-log::package.health.hash_secret.label'),
            $separate ? __('capell-mail-log::package.health.hash_secret.ready') : __('capell-mail-log::package.health.hash_secret.not_ready'),
            __('capell-mail-log::package.health.hash_secret.remediation'),
            DoctorCheckSeverity::Warning,
        );
    }

    private function result(string $id, bool $passed, string $label, string $message, string $remediation, DoctorCheckSeverity $severity = DoctorCheckSeverity::Critical): DoctorCheckResultData
    {
        return new DoctorCheckResultData(
            label: $label,
            passed: $passed,
            message: $message,
            remediation: $passed ? null : $remediation,
            id: $id,
            severity: $severity,
        );
    }

    private function listens(string $event, string $listener): bool
    {
        foreach (Event::getRawListeners()[$event] ?? [] as $registered) {
            if ($registered === $listener || (is_array($registered) && ($registered[0] ?? null) === $listener)) {
                return true;
            }
        }

        return false;
    }

    private function filled(string $key): bool
    {
        $value = Config::get($key);

        return is_string($value) && $value !== '';
    }

    private function lastPurgedAt(): ?CarbonImmutable
    {
        try {
            $value = resolve(MailLogSettings::class)->last_purged_at;

            return is_string($value) && $value !== '' ? CarbonImmutable::parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function usedFallbackRecently(): bool
    {
        try {
            return MailLogEntry::query()->whereNotNull('fallback_from')->where('created_at', '>', now()->subDay())->exists();
        } catch (Throwable) {
            return false;
        }
    }

    private function hasRows(): bool
    {
        try {
            return MailLogEntry::query()->exists();
        } catch (Throwable) {
            return false;
        }
    }
}
