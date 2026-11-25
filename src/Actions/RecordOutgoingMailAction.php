<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\Core\Data\Messaging\OutboundMessageSourceData;
use Capell\MailLog\Enums\MailLogRecipientKind;
use Capell\MailLog\Enums\MailLogStatus;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\MailLogRecipient;
use Capell\MailLog\Support\InFlightMailRegistry;
use Capell\MailLog\Support\MailLogHeader;
use Capell\MailLog\Support\OutboundMessageOriginTracker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Records a message as Laravel hands it to the mail transport: who it is for (as keyed hashes),
 * which class built it, its subject and mailer. The body and attachments are never read.
 *
 * @method static MailLogEntry|null run(Email $message, array<array-key, mixed> $data, ?OutboundMessageSourceData $source = null)
 */
final class RecordOutgoingMailAction
{
    use AsFake;
    use AsObject;

    private const int SUBJECT_LENGTH = 255;

    private const int CLASS_LENGTH = 255;

    /**
     * @param  array<array-key, mixed>  $data
     */
    public function handle(Email $message, array $data, ?OutboundMessageSourceData $source = null): ?MailLogEntry
    {
        if (! ResolveMailLogSettingsAction::run()->enabled) {
            return null;
        }

        $source ??= ResolveOutboundMessageSourceAction::run($data);
        $origin = resolve(OutboundMessageOriginTracker::class)->current();

        $recipients = [
            ...$this->hashes($message->getTo(), MailLogRecipientKind::To),
            ...$this->hashes($message->getCc(), MailLogRecipientKind::Cc),
            ...$this->hashes($message->getBcc(), MailLogRecipientKind::Bcc),
        ];

        // One transaction, so a failure part-way never leaves an entry without its recipients.
        $entry = DB::transaction(static function () use ($data, $message, $recipients, $source, $origin): MailLogEntry {
            $entry = MailLogEntry::query()->create([
                'uuid' => (string) Str::uuid(),
                'mailer' => self::bounded($data['mailer'] ?? null, 64),
                'mailable_class' => self::bounded($data['__laravel_mailable'] ?? null, self::CLASS_LENGTH),
                'notification_class' => self::bounded($data['__laravel_notification'] ?? null, self::CLASS_LENGTH),
                'subject' => self::bounded($message->getSubject(), self::SUBJECT_LENGTH),
                'recipient_count' => min(65535, count($recipients)),
                'status' => MailLogStatus::Sending,
                'source_key' => self::bounded($source->key(), 191),
                'owning_package' => self::bounded($source->owningPackage, 191),
                'origin_type' => $origin->type,
                'origin_name' => self::bounded($origin->name, self::CLASS_LENGTH),
            ]);

            if ($recipients !== []) {
                $entry->recipients()->createMany($recipients);
            }

            return $entry;
        });

        MailLogHeader::attach($message, $entry->uuid);
        resolve(InFlightMailRegistry::class)->add($entry->uuid);

        return $entry;
    }

    private static function bounded(mixed $value, int $length): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return mb_substr(trim($value), 0, $length);
    }

    /**
     * @param  array<int, Address>  $addresses
     * @return list<array{kind: MailLogRecipientKind, recipient_hash: string}>
     */
    private function hashes(array $addresses, MailLogRecipientKind $kind): array
    {
        $rows = [];

        foreach ($addresses as $address) {
            $hash = MailLogRecipient::hashAddress($address->getAddress());

            if ($hash !== null) {
                $rows[] = ['kind' => $kind, 'recipient_hash' => $hash];
            }
        }

        return $rows;
    }
}
