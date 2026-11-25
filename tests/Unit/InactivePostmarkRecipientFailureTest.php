<?php

declare(strict_types=1);

use Capell\MailLog\Support\InactivePostmarkRecipientFailure;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @param  array<string, mixed>|null  $body  null makes the body unreadable
 */
function postmarkApiResponse(?array $body): ResponseInterface
{
    return new class($body) implements ResponseInterface
    {
        /**
         * @param  array<string, mixed>|null  $body
         */
        public function __construct(private readonly ?array $body) {}

        public function getStatusCode(): int
        {
            return 422;
        }

        /**
         * @return array<string, list<string>>
         */
        public function getHeaders(bool $throw = true): array
        {
            return [];
        }

        public function getContent(bool $throw = true): string
        {
            return json_encode($this->body, JSON_THROW_ON_ERROR);
        }

        /**
         * @return array<string, mixed>
         */
        public function toArray(bool $throw = true): array
        {
            if ($this->body === null) {
                throw new JsonException('Response body is not JSON.');
            }

            return $this->body;
        }

        public function cancel(): void {}

        public function getInfo(?string $type = null): mixed
        {
            return null;
        }
    };
}

it('treats a Postmark API 406 response as a suppression', function (): void {
    // Catches: an inactive recipient refused by the Postmark API being logged as a transport fault.
    $exception = new HttpTransportException('Unable to send an email.', postmarkApiResponse(['ErrorCode' => 406, 'Message' => 'Inactive recipient']));

    expect(InactivePostmarkRecipientFailure::matches($exception))->toBeTrue();
});

it('treats any other Postmark API error as a failure', function (): void {
    // Catches: every API error, such as a bad server token, being hidden as a suppression.
    $exception = new HttpTransportException('Unable to send an email.', postmarkApiResponse(['ErrorCode' => 10, 'Message' => 'Bad or missing server token']));

    expect(InactivePostmarkRecipientFailure::matches($exception))->toBeFalse();
});

it('falls back to the message when the API response cannot be read', function (): void {
    // Catches: an unreadable response body throwing out of the failure listener.
    $exception = new HttpTransportException('Unable to send an email: recipient marked as inactive (code 406).', postmarkApiResponse(null));

    expect(InactivePostmarkRecipientFailure::matches($exception))->toBeTrue();
});

it('ignores errors that are not mail transport failures', function (): void {
    // Catches: an application error that mentions code 406 being recorded as a suppression.
    expect(InactivePostmarkRecipientFailure::matches(new RuntimeException('inactive recipient code 406')))->toBeFalse()
        ->and(InactivePostmarkRecipientFailure::matches(new TransportException('Connection refused')))->toBeFalse();
});
