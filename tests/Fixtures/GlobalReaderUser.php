<?php

declare(strict_types=1);

namespace Capell\MailLog\Tests\Fixtures;

use Capell\Tests\Fixtures\Models\User;
use Override;

final class GlobalReaderUser extends User
{
    protected $table = 'users';

    public function guardName(): string
    {
        return 'web';
    }

    #[Override]
    public function isGlobalAdmin(): bool
    {
        return true;
    }

    #[Override]
    public function getMorphClass(): string
    {
        return User::class;
    }
}
