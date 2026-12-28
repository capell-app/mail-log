<?php

declare(strict_types=1);

namespace Capell\MailLog\Support;

use Capell\Admin\Support\Embedded\CapellPeople;
use Capell\Core\Enums\Install\InstallMode;
use Capell\MailLog\Models\MailLogEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;

/**
 * The users the mail log policy lets read the log: global administrators holding the permission
 * directly, through a role, or through a super-admin role the permission gate grants everything.
 */
final class MailLogAdministrators
{
    /** @return list<Model> */
    public static function all(): array
    {
        $candidates = InstallMode::isEmbedded() ? CapellPeople::holding()->all() : self::peopleWithRights();

        return array_values(array_filter(
            $candidates,
            static fn (Model $user): bool => Gate::forUser($user)->allows('viewAny', MailLogEntry::class),
        ));
    }

    /** @return array<int, Model> */
    private static function peopleWithRights(): array
    {
        $model = Config::string('auth.providers.users.model', '');

        if ($model === '' || ! is_subclass_of($model, Model::class) || ! method_exists($model, 'roles') || ! method_exists($model, 'permissions')) {
            return [];
        }

        return $model::query()
            ->where(static fn (Builder $query): Builder => $query->whereHas('roles')->orWhereHas('permissions'))
            ->get()
            ->all();
    }
}
