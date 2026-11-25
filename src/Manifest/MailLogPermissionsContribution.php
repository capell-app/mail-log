<?php

declare(strict_types=1);

namespace Capell\MailLog\Manifest;

use Capell\Core\Contracts\Extensions\DeclaresPermissions;
use Capell\Core\Contracts\Extensions\ExtensionContribution;
use Capell\Core\Contracts\Extensions\RegistersExtensionPermission;
use Capell\Core\Data\Permissions\PermissionData;
use Capell\Core\Data\Permissions\PermissionSetData;

final class MailLogPermissionsContribution implements DeclaresPermissions, ExtensionContribution, RegistersExtensionPermission
{
    /** The keys capell.json `permissions` lists, which its checks name literally. */
    public const array KEYS = [
        'View:MailLogEntry',
        'Review:OutboundMessageSource',
        'Manage:OutboundHeldMessage',
    ];

    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }

    public function permissions(): PermissionSetData
    {
        return new PermissionSetData(array_map(
            static fn (string $key): PermissionData => new PermissionData(
                key: $key,
                label: (string) __('capell-mail-log::permissions.labels.' . $key),
                group: (string) __('capell-mail-log::permissions.groups.' . $key),
            ),
            self::KEYS,
        ));
    }
}
