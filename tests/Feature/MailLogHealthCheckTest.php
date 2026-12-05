<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Capell\MailLog\Enums\MailLogStatus;
use Capell\MailLog\Health\MailLogHealthCheck;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\MailLogRecipient;
use Capell\MailLog\Providers\MailLogServiceProvider;
use Capell\MailLog\Settings\MailLogSettings;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// The missing-storage scenario drops mail recipients before running the storage diagnostic.
uses(UsesIsolatedMigrationDatabase::class);

it('passes on a working install with no Postmark mailer', function (): void {
    // Catches: a healthy install reporting a problem.
    expect(MailLogHealthCheck::passed())->toBeTrue()
        ->and(MailLogHealthCheck::runDiagnostics()->pluck('id')->all())->toBe([
            'mail.log.installed',
            'mail.log.storage.tables',
            'mail.log.mail.listeners',
            'mail.log.postmark.webhook',
            'mail.log.fallback',
            'mail.log.purge',
            'mail.log.hash_secret',
        ]);
});

it('names the missing install when the package is present but not installed', function (): void {
    // Catches: a site with the webhook env set but no Mail Log runtime, where Postmark only sees a 405 and the doctor
    // reports nothing that says the extension was never installed.
    CapellCore::forcePackageInstalled(MailLogServiceProvider::$packageName, false);

    try {
        $results = MailLogHealthCheck::runDiagnostics();
        $result = $results->sole();

        expect($result->id)->toBe('mail.log.installed')
            ->and($result->passed)->toBeFalse()
            ->and($result->message)->toContain('not installed')
            ->and($result->remediation)->toContain('capell:extension-install capell-app/mail-log')
            ->and(MailLogHealthCheck::passed())->toBeFalse();
    } finally {
        CapellCore::forcePackageInstalled(MailLogServiceProvider::$packageName);
    }
});

it('declares its health check in the manifest for the diagnostics report', function (): void {
    // Catches: the check class being renamed or dropped from the manifest, so the doctor report stops listing mail log.
    /** @var array{healthChecks?: list<array{class: string}>} $manifest */
    $manifest = json_decode((string) file_get_contents(__DIR__ . '/../../capell.json'), true, 512, JSON_THROW_ON_ERROR);
    $declared = array_column($manifest['healthChecks'] ?? [], 'class');

    expect($declared)->toContain(MailLogHealthCheck::class);
});

it('warns when the site sends through Postmark without webhook credentials', function (): void {
    // Catches: deliveries and bounces silently never arriving because the webhook cannot authenticate.
    config()->set('mail.mailers.postmark', ['transport' => 'postmark']);
    config()->set('mail.default', 'postmark');
    config()->set('mail-log.postmark.webhook_username', null);

    expect((new MailLogHealthCheck)->postmarkWebhookCheck()->passed)->toBeFalse();

    config()->set('mail-log.postmark.webhook_username', 'hook');
    config()->set('mail-log.postmark.webhook_password', 'secret');

    expect((new MailLogHealthCheck)->postmarkWebhookCheck()->passed)->toBeTrue();
});

it('warns when rows exist and the daily clean-up has not run for two days', function (): void {
    // Catches: a stopped scheduler keeping rows past the retention setting unnoticed.
    MailLogEntry::query()->create(['uuid' => (string) Str::uuid(), 'status' => MailLogStatus::Sent]);

    expect((new MailLogHealthCheck)->purgeCheck()->passed)->toBeFalse();

    $settings = resolve(MailLogSettings::class);
    $settings->last_purged_at = now()->subHour()->toIso8601String();
    $settings->save();

    expect((new MailLogHealthCheck)->purgeCheck()->passed)->toBeTrue();
});

it('fails when the storage tables are missing', function (): void {
    // Catches: an unmigrated install looking healthy while recording nothing.
    Schema::drop((new MailLogRecipient)->getTable());

    expect((new MailLogHealthCheck)->storageTablesCheck()->passed)->toBeFalse();
});

it('flags a fallback mailer that is misconfigured or has been needed in the last day', function (): void {
    // Catches: a fallback that silently cannot retry (missing or identical mailers), or a failing primary nobody notices.
    expect((new MailLogHealthCheck)->fallbackCheck()->passed)->toBeTrue();

    config()->set('mail.mailers.resilient', ['transport' => 'capell-fallback', 'primary' => 'array', 'fallback' => 'array']);

    expect((new MailLogHealthCheck)->fallbackCheck()->passed)->toBeFalse();

    config()->set('mail.mailers.resilient.fallback', 'log');

    expect((new MailLogHealthCheck)->fallbackCheck()->passed)->toBeTrue();

    MailLogEntry::query()->create(['uuid' => (string) Str::uuid(), 'status' => MailLogStatus::Sent, 'fallback_from' => 'array']);

    expect((new MailLogHealthCheck)->fallbackCheck()->passed)->toBeFalse();
});

it('warns when recipient hashing falls back to the application key, and passes with a separate secret', function (): void {
    // Catches: rotating APP_KEY silently orphaning every stored address hash, so privacy exports and erasures stop finding mail.
    config()->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));

    config()->set('mail-log.hash_secret', null);
    expect((new MailLogHealthCheck)->hashSecretCheck()->passed)->toBeFalse();

    config()->set('mail-log.hash_secret', config('app.key'));
    expect((new MailLogHealthCheck)->hashSecretCheck()->passed)->toBeFalse();

    config()->set('mail-log.hash_secret', 'a-separate-long-random-secret');
    expect((new MailLogHealthCheck)->hashSecretCheck()->passed)->toBeTrue();
});
