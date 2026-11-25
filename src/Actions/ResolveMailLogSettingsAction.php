<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\MailLog\Data\MailLogSettingsData;
use Capell\MailLog\Settings\MailLogSettings;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Reads the stored settings, falling back to the defaults while the settings rows do not exist yet
 * (a fresh install before its settings migration), so mail keeps flowing and is still recorded.
 *
 * @method static MailLogSettingsData run()
 */
final class ResolveMailLogSettingsAction
{
    use AsFake;
    use AsObject;

    public const int DEFAULT_RETENTION_DAYS = 90;

    public function handle(): MailLogSettingsData
    {
        try {
            /** @var MailLogSettings $settings */
            $settings = resolve(MailLogSettings::class);

            return new MailLogSettingsData($settings->enabled, max(1, $settings->retention_days));
        } catch (Throwable) {
            return new MailLogSettingsData(true, self::DEFAULT_RETENTION_DAYS);
        }
    }
}
