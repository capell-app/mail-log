<?php

declare(strict_types=1);

namespace Capell\MailLog\Support\Breaker;

use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Override;
use Symfony\Component\Mime\Email;

/**
 * Mail held at `MessageSending`: the built message, the mailer it was going through and the class
 * names Laravel attaches, so a released copy is attributed and logged like the original. View data
 * is not kept.
 */
final readonly class HeldMailPayload implements HeldOutboundMessagePayload
{
    /**
     * @param  array<string, string>  $attribution
     */
    public function __construct(
        public Email $message,
        public ?string $mailer,
        public array $attribution,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function fromSending(Email $message, array $data): self
    {
        $attribution = [];

        foreach (['__laravel_mailable', '__laravel_notification'] as $key) {
            if (isset($data[$key]) && is_string($data[$key])) {
                $attribution[$key] = $data[$key];
            }
        }

        return new self($message, isset($data['mailer']) && is_string($data['mailer']) ? $data['mailer'] : null, $attribution);
    }

    #[Override]
    public function recipientAddresses(): array
    {
        $addresses = [];

        foreach ([$this->message->getTo(), $this->message->getCc(), $this->message->getBcc()] as $group) {
            foreach ($group as $address) {
                $addresses[] = $address->getAddress();
            }
        }

        return $addresses;
    }

    #[Override]
    public function deliver(): void
    {
        $original = $this->message;

        Mail::mailer($this->mailer)->send([], $this->attribution, static function (Message $message) use ($original): void {
            $copy = $message->getSymfonyMessage();
            $copy->setHeaders(clone $original->getHeaders());

            // Rebuilt from its parts, so listeners that read the text or HTML see the message as it was.
            if ($original->getTextBody() !== null) {
                $copy->text($original->getTextBody(), $original->getTextCharset() ?? 'utf-8');
            }

            if ($original->getHtmlBody() !== null) {
                $copy->html($original->getHtmlBody(), $original->getHtmlCharset() ?? 'utf-8');
            }

            foreach ($original->getAttachments() as $attachment) {
                $copy->addPart($attachment);
            }

            if ($original->getTextBody() === null && $original->getHtmlBody() === null && $original->getAttachments() === []) {
                $copy->setBody($original->getBody());
            }
        });
    }
}
