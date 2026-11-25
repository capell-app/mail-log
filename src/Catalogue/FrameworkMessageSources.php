<?php

declare(strict_types=1);

namespace Capell\MailLog\Catalogue;

/**
 * Messages sent by the framework itself, such as Filament's admin-panel database notifications.
 * They are recorded in the catalogue but start reviewed and never alert administrators. This is an
 * explicit list of vendor namespaces, never a guess from the class.
 */
final class FrameworkMessageSources
{
    /** @var list<string> */
    public const array NAMESPACES = [
        'Illuminate\\',
        'Filament\\',
    ];

    public static function includes(?string $class): bool
    {
        if ($class === null) {
            return false;
        }

        return array_any(self::NAMESPACES, fn (string $namespace): bool => str_starts_with(ltrim($class, '\\'), $namespace));
    }
}
