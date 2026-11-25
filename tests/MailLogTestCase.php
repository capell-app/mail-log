<?php

declare(strict_types=1);

namespace Capell\MailLog\Tests;

use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Core\Facades\CapellCore;
use Capell\MailLog\Providers\MailLogServiceProvider;
use Capell\MailLog\Providers\MigrationMetadataServiceProvider;
use Capell\Tests\AbstractTestCase;
use Illuminate\Foundation\Application;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Livewire\LivewireServiceProvider;
use Override;
use Symfony\Component\Mailer\SentMessage;
use UnexpectedValueException;

class MailLogTestCase extends AbstractTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->registerAndMigrateSettings(
            ['2026_11_22_000002_add_mail_log_settings'],
            __DIR__ . '/../database/settings',
        );
    }

    /**
     * Messages the array mailer has sent. A method here and not a function in one test file, because Pest
     * runs files in separate workers and a helper declared in one file is missing from the others.
     *
     * @return Collection<int, SentMessage>
     */
    protected function sentArrayMessages(): Collection
    {
        $transport = Mail::mailer('array')->getSymfonyTransport();

        if (! $transport instanceof ArrayTransport) {
            throw new UnexpectedValueException('The array mailer is not using the array transport.');
        }

        return $transport->messages();
    }

    protected function getPackageServiceName(): string
    {
        return 'capell-mail-log';
    }

    /**
     * @param  Application  $app
     * @return class-string[]
     */
    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            AdminPanelProvider::class,
            AdminServiceProvider::class,
            LivewireServiceProvider::class,
            MigrationMetadataServiceProvider::class,
            MailLogServiceProvider::class,
        ];
    }

    /**
     * @param  Application  $app
     */
    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        parent::getEnvironmentSetUp($app);

        CapellCore::forcePackageInstalled(AdminServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(MailLogServiceProvider::$packageName);

        config()->set('mail.default', 'array');
        config()->set('mail.from.address', 'no-reply@example.com');
        config()->set('queue.default', 'sync');
        config()->set('mail-log.hash_secret', 'mail-log-test-secret');
    }
}
