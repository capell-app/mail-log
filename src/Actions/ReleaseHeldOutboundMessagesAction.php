<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\MailLog\Enums\HeldOutboundMessageStatus;
use Capell\MailLog\Models\OutboundHeldMessage;
use Capell\MailLog\Support\Breaker\HeldOutboundMessagePayload;
use Capell\MailLog\Support\Breaker\OutboundMessageCircuitBreaker;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;
use UnexpectedValueException;

/**
 * Sends held messages, each at most once. Each row is locked, re-checked and marked as sending in
 * its own committed step before anything is sent, so two administrators, a double click or a crash
 * cannot send it twice. The send runs with the breaker off and is recorded by the mail log as usual.
 * A message whose send fails goes back to held.
 * Releasing messages does not resume their source; that is a separate decision.
 *
 * @method static int run(iterable<int> $ids, ?Authenticatable $user = null)
 */
final class ReleaseHeldOutboundMessagesAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly OutboundMessageCircuitBreaker $breaker,
    ) {}

    /**
     * @param  iterable<int>  $ids
     * @return int the number of messages sent
     */
    public function handle(iterable $ids, ?Authenticatable $user = null): int
    {
        $sent = 0;

        foreach ($ids as $id) {
            $sent += $this->releaseOne((int) $id, $user);
        }

        return $sent;
    }

    private function releaseOne(int $id, ?Authenticatable $user): int
    {
        // Claim the row in its own committed step, so it is never sent by two releases or sent again.
        $serialised = DB::transaction(static function () use ($id): ?string {
            $held = OutboundHeldMessage::query()->whereKey($id)->lockForUpdate()->first();

            if (! $held instanceof OutboundHeldMessage || ! $held->isReleasable()) {
                return null;
            }

            $raw = $held->getRawOriginal('payload');
            $payload = is_string($raw) ? $raw : null;
            $held->forceFill(['status' => HeldOutboundMessageStatus::Sending])->save();

            return $payload;
        });

        if ($serialised === null) {
            return 0;
        }

        try {
            // The framework decrypts and restores it; only this application's key could have written it.
            $payload = Crypt::decrypt($serialised);

            if (! $payload instanceof HeldOutboundMessagePayload) {
                throw new UnexpectedValueException('The held message could not be restored.');
            }

            $this->breaker->bypass(static function () use ($payload): void {
                $payload->deliver();
            });
        } catch (Throwable $throwable) {
            Log::warning('Mail log could not release a held message; it stays held.', ['exception' => $throwable::class]);
            OutboundHeldMessage::query()->whereKey($id)->where('status', HeldOutboundMessageStatus::Sending)->update(['status' => HeldOutboundMessageStatus::Held]);

            return 0;
        }

        OutboundHeldMessage::query()->whereKey($id)->update([
            'status' => HeldOutboundMessageStatus::Released,
            'payload' => null,
            'recipient_hashes' => null,
            'decided_at' => CarbonImmutable::now(),
            'decided_by' => $user?->getAuthIdentifier(),
            'updated_at' => CarbonImmutable::now(),
        ]);

        return 1;
    }
}
