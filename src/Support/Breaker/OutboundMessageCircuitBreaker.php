<?php

declare(strict_types=1);

namespace Capell\MailLog\Support\Breaker;

use Capell\Core\Data\Messaging\OutboundMessageSourceData;
use Capell\Core\Enums\Messaging\OutboundMessageKind;
use Capell\MailLog\Actions\AlertAdminsOfHeldOutboundMessagesAction;
use Capell\MailLog\Enums\HeldOutboundMessageStatus;
use Capell\MailLog\Enums\OutboundMessageHoldReason;
use Capell\MailLog\Models\MailLogRecipient;
use Capell\MailLog\Models\OutboundHeldMessage;
use Capell\MailLog\Models\OutboundMessageBreaker as BreakerRow;
use Capell\MailLog\Models\OutboundMessageSource;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Decides, just before a message reaches its transport, whether it may go. A source sending far
 * more than it should is tripped: that message and every later one from the source is kept back,
 * encrypted, for an administrator to release or discard, and administrators are told at once.
 *
 * Sign-in and security sources are held only when their own source trips. The global pause and the
 * global limit never hold them, so an attack through one source cannot stop password resets.
 */
final class OutboundMessageCircuitBreaker
{
    private bool $bypassing = false;

    public function __construct(
        private readonly OutboundMessageRateCounter $counter,
    ) {}

    /**
     * @param  Closure(): HeldOutboundMessagePayload  $payload  builds the message to keep if it is held
     */
    public function allows(OutboundMessageSourceData $source, Closure $payload): bool
    {
        if ($this->bypassing || ! Config::boolean('mail-log.breaker.enabled', true) || $this->isExempt($source)) {
            return true;
        }

        $key = $source->key();
        $critical = $this->isSecurityCritical($source);
        $tripped = BreakerRow::query()->whereIn('scope_key', [$key, BreakerRow::GLOBAL_SCOPE])->pluck('scope_key')->all();

        if (in_array($key, $tripped, true)) {
            return $this->hold($source, $payload, OutboundMessageHoldReason::SourceHeld);
        }

        if (! $critical && in_array(BreakerRow::GLOBAL_SCOPE, $tripped, true)) {
            return $this->hold($source, $payload, OutboundMessageHoldReason::Paused);
        }

        $sourceCount = $this->counter->hit($key);
        $globalCount = $this->counter->hit(BreakerRow::GLOBAL_SCOPE);

        if ($globalCount > Config::integer('mail-log.breaker.global_hourly_limit', 5000)) {
            if ($critical) {
                $this->trip(BreakerRow::GLOBAL_SCOPE, OutboundMessageHoldReason::GlobalLimit, $source);
            } else {
                $allowed = $this->hold($source, $payload, OutboundMessageHoldReason::GlobalLimit);
                $this->trip(BreakerRow::GLOBAL_SCOPE, OutboundMessageHoldReason::GlobalLimit, $source);

                return $allowed;
            }
        }

        $reason = $this->overLimit($source, $critical, $sourceCount);

        if ($reason instanceof OutboundMessageHoldReason) {
            $allowed = $this->hold($source, $payload, $reason);
            $this->trip($key, $reason, $source);

            return $allowed;
        }

        return true;
    }

    /**
     * Runs `$callback` with every check off, for releasing held messages and sending the alert.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function bypass(Closure $callback): mixed
    {
        $previous = $this->bypassing;
        $this->bypassing = true;

        try {
            return $callback();
        } finally {
            $this->bypassing = $previous;
        }
    }

    /**
     * Only a notification can be security-critical: its class comes from the object Laravel is
     * sending. A class name read from mail data could be set by whoever sends the mail.
     */
    public function isSecurityCritical(OutboundMessageSourceData $source): bool
    {
        return $source->kind === OutboundMessageKind::Notification
            && $source->sourceClass !== null
            && in_array($source->sourceClass, $this->securityCriticalSources(), true);
    }

    /**
     * Read a numeric setting whether it is written as an integer, a float or a numeric env string.
     * `Config::float()` refuses the integer the shipped config uses, which threw on every send from a
     * source with a baseline and left that mail unlogged and unguarded.
     */
    private static function number(string $key, float $default): float
    {
        $value = Config::get($key, $default);

        return is_numeric($value) ? (float) $value : $default;
    }

    private function overLimit(OutboundMessageSourceData $source, bool $critical, int $count): ?OutboundMessageHoldReason
    {
        /** @var array<string, int> $overrides */
        $overrides = (array) Config::get('mail-log.breaker.source_limits', []);
        $default = $critical
            ? Config::integer('mail-log.breaker.security_hourly_limit', 2000)
            : Config::integer('mail-log.breaker.source_hourly_limit', 500);
        $limit = (int) ($overrides[$source->key()] ?? $default);

        if ($count > $limit) {
            return OutboundMessageHoldReason::SourceLimit;
        }

        $row = OutboundMessageSource::query()->where('source_key', $source->key())->first(['first_seen_at', 'hourly_baseline']);

        if (! $critical && $count > Config::integer('mail-log.breaker.suspicious_hourly_limit', 20) && $this->isSuspicious($source, $row)) {
            return OutboundMessageHoldReason::Suspicious;
        }

        $baseline = $row instanceof OutboundMessageSource ? $row->hourlyBaseline() : 0.0;

        if ($baseline > 0) {
            $spike = max(Config::integer('mail-log.breaker.spike_floor', 50), (int) ceil($baseline * self::number('mail-log.breaker.spike_multiplier', 10.0)));

            if ($count > $spike) {
                return OutboundMessageHoldReason::Spike;
            }
        }

        return null;
    }

    private function isSuspicious(OutboundMessageSourceData $source, ?OutboundMessageSource $row): bool
    {
        if ($source->kind === OutboundMessageKind::Unattributed || ! $row instanceof OutboundMessageSource) {
            return true;
        }

        $firstSeen = $row->first_seen_at;

        return ! $firstSeen instanceof CarbonImmutable
            || $firstSeen->greaterThan(CarbonImmutable::now()->subHours(Config::integer('mail-log.breaker.new_source_hours', 24)));
    }

    /** @return list<string>|null */
    private function recipientHashes(HeldOutboundMessagePayload $payload): ?array
    {
        try {
            $hashes = array_values(array_unique(array_filter(array_map(MailLogRecipient::hashAddress(...), $payload->recipientAddresses()), is_string(...))));
        } catch (Throwable) {
            return null;
        }

        return $hashes === [] ? null : $hashes;
    }

    private function isExempt(OutboundMessageSourceData $source): bool
    {
        /** @var list<string> $channels */
        $channels = (array) Config::get('mail-log.breaker.exempt_channels', ['database', 'broadcast']);

        return in_array($source->channel, $channels, true);
    }

    /** @return list<string> */
    private function securityCriticalSources(): array
    {
        return array_values(array_filter((array) Config::get('mail-log.breaker.security_critical_sources', []), is_string(...)));
    }

    /** Trips the breaker and alerts once. Called after the message is held, so a failure here never lets it go. */
    private function trip(string $scope, OutboundMessageHoldReason $reason, OutboundMessageSourceData $source): void
    {
        try {
            $row = BreakerRow::query()->firstOrCreate(['scope_key' => $scope], ['reason' => $reason, 'tripped_at' => CarbonImmutable::now()]);

            if ($row->wasRecentlyCreated) {
                $this->bypass(static fn (): int => AlertAdminsOfHeldOutboundMessagesAction::run($row, $source));
            }
        } catch (UniqueConstraintViolationException) {
            // Another process tripped it at the same moment and sends the alert.
        } catch (Throwable $throwable) {
            Log::error('Mail log could not trip the circuit breaker or alert administrators.', ['exception' => $throwable::class]);
        }
    }

    /**
     * Keeps the message back and cancels this send. A message that cannot be kept for release is
     * still recorded, without its content, and is not sent.
     *
     * @param  Closure(): HeldOutboundMessagePayload  $payload
     */
    private function hold(OutboundMessageSourceData $source, Closure $payload, OutboundMessageHoldReason $reason): bool
    {
        try {
            $held = $payload();
        } catch (Throwable $throwable) {
            Log::warning('Mail log held a message it could not keep for release.', ['exception' => $throwable::class]);
            $held = null;
        }

        try {
            OutboundHeldMessage::query()->create([
                'source_key' => $source->key(),
                'channel' => $source->channel,
                'reason' => $reason,
                'status' => HeldOutboundMessageStatus::Held,
                'payload' => $held,
                'recipient_hashes' => $held instanceof HeldOutboundMessagePayload ? $this->recipientHashes($held) : null,
                'held_at' => CarbonImmutable::now(),
            ]);
        } catch (Throwable $throwable) {
            // The decision stands: a message the breaker stopped is not sent because it could not be stored.
            Log::error('Mail log could not store a held message; it was not sent.', ['exception' => $throwable::class, 'source' => $source->key()]);
        }

        return false;
    }
}
