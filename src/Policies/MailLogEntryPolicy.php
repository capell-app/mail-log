<?php

declare(strict_types=1);

namespace Capell\MailLog\Policies;

use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Admin\Support\SiteScope;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\MailLog\Models\MailLogEntry;
use Illuminate\Foundation\Auth\User;
use Throwable;

/**
 * The log carries no site, so a site-scoped user could not be limited to their own site's mail:
 * only global administrators who also hold the permission may list or open it. Nobody may change
 * or delete a row from the admin; the retention clean-up and privacy erasure are the only writers.
 */
final class MailLogEntryPolicy
{
    use ResolvesShieldPermission;

    public const string SUBJECT = 'MailLogEntry';

    public function viewAny(User $user): bool
    {
        return SiteScope::isGlobalActor($user) && $this->hasAnyPermission($user, ['view_any', 'view']);
    }

    public function view(User $user, MailLogEntry $entry): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, MailLogEntry $entry): bool
    {
        return false;
    }

    public function delete(User $user, MailLogEntry $entry): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    /**
     * @param  list<string>  $abilities
     */
    private function hasAnyPermission(User $user, array $abilities): bool
    {
        foreach ($abilities as $ability) {
            try {
                if (resolve(UserAccess::class)->hasPermission($user, self::permission($ability, self::SUBJECT))) {
                    return true;
                }
            } catch (Throwable) {
                continue;
            }
        }

        return false;
    }
}
