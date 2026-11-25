<?php

declare(strict_types=1);

namespace Capell\MailLog\Support\Breaker;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Counts messages per source in hourly buckets held in the cache, and estimates the rolling hour as
 * this hour's count plus the share of last hour's count that still falls inside the window. Two
 * buckets per check keep the cost flat however fast a source sends.
 */
final class OutboundMessageRateCounter
{
    private const string PREFIX = 'capell-mail-log:breaker:';

    public function hit(string $scope, ?CarbonImmutable $at = null): int
    {
        $at ??= CarbonImmutable::now();
        $key = $this->key($scope, $at);

        Cache::add($key, 0, $at->startOfHour()->addHours(3));
        $current = self::integer(Cache::increment($key));
        $previous = self::integer(Cache::get($this->key($scope, $at->subHour()), 0));
        $remaining = 1 - ($at->minute * 60 + $at->second) / 3600;

        return $current + (int) floor($previous * $remaining);
    }

    /** Forgets the rolling hour, so a source an administrator resumes starts counting afresh. */
    public function reset(string $scope, ?CarbonImmutable $at = null): void
    {
        $at ??= CarbonImmutable::now();
        Cache::forget($this->key($scope, $at));
        Cache::forget($this->key($scope, $at->subHour()));
    }

    /** The count of the whole hour that ended before `$at`. */
    public function previousHour(string $scope, ?CarbonImmutable $at = null): int
    {
        return self::integer(Cache::get($this->key($scope, ($at ?? CarbonImmutable::now())->subHour()), 0));
    }

    private static function integer(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function key(string $scope, CarbonImmutable $at): string
    {
        return self::PREFIX . hash('sha256', $scope) . ':' . $at->format('YmdH');
    }
}
