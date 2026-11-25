<?php

declare(strict_types=1);

use Capell\Core\Contracts\Extensions\ChecksExtensionHealth;
use Capell\Core\Contracts\Extensions\ExtensionContribution;
use Capell\MailLog\Manifest\MailLogPermissionsContribution;

/**
 * @return array<array-key, mixed>
 */
function mailLogManifestArray(mixed $value): array
{
    if (! is_array($value)) {
        throw new UnexpectedValueException('The mail log manifest has a malformed section.');
    }

    return $value;
}

function mailLogManifestString(mixed $value): string
{
    if (! is_string($value)) {
        throw new UnexpectedValueException('The mail log manifest has a malformed class name.');
    }

    return $value;
}

/**
 * @return array<array-key, mixed>
 */
function mailLogManifest(string ...$path): array
{
    $section = mailLogManifestArray(json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/capell.json'), true, flags: JSON_THROW_ON_ERROR));

    foreach ($path as $key) {
        $section = mailLogManifestArray($section[$key] ?? null);
    }

    return $section;
}

it('names only classes that exist and implement a Capell contribution contract', function (): void {
    // Catches: a renamed or deleted class left in capell.json, which fails package discovery on install.
    foreach (mailLogManifest('contributes') as $contribution) {
        $contribution = mailLogManifestArray($contribution);
        $class = mailLogManifestString($contribution['class'] ?? null);

        expect(class_exists($class))->toBeTrue($class)
            ->and(is_subclass_of($class, ExtensionContribution::class) || is_subclass_of($class, ChecksExtensionHealth::class))->toBeTrue($class);

        foreach (['resourceClass', 'modelClass', 'settingsClass', 'checkClass'] as $key) {
            if (isset($contribution[$key])) {
                $declared = mailLogManifestString($contribution[$key]);
                expect(class_exists($declared))->toBeTrue($declared);
            }
        }
    }

    $providers = array_map(mailLogManifestArray(...), array_values(mailLogManifest('providers')));

    foreach ([...mailLogManifest('actions'), ...mailLogManifest('settings'), ...array_merge(...$providers)] as $class) {
        $class = mailLogManifestString($class);
        expect(class_exists($class))->toBeTrue($class);
    }
});

it('declares the same permission keys the permission contribution registers', function (): void {
    // Catches: the policy's permission missing from the role editor because the lists drifted.
    expect(mailLogManifest('permissions'))->toBe(MailLogPermissionsContribution::KEYS)
        ->and(mailLogManifest('security', 'adminSurface', 'permissions'))->toBe(MailLogPermissionsContribution::KEYS)
        ->and((new MailLogPermissionsContribution)->permissions()->permissions[0]->label)->toBe('View the mail log');
});

it('declares the webhook route it registers', function (): void {
    // Catches: the security inventory missing a public write endpoint.
    $route = app('router')->getRoutes()->getByName('capell-mail-log.postmark-webhook');

    if ($route === null) {
        throw new UnexpectedValueException('The Postmark webhook route is not registered.');
    }

    expect($route->methods())->toContain('POST')
        ->and(mailLogManifest('security', 'publicSurface', 'webhookRoutes'))->toContain(
            sprintf('POST /%s (capell-mail-log.postmark-webhook)', $route->uri()),
            'POST /capell/webhooks/mail-log/mailgun (capell-mail-log.mailgun-webhook)',
            'POST /capell/webhooks/mail-log/resend (capell-mail-log.resend-webhook)',
            'POST /capell/webhooks/mail-log/ses (capell-mail-log.ses-webhook)',
        );
});
