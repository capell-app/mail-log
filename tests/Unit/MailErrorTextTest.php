<?php

declare(strict_types=1);

use Capell\MailLog\Support\MailErrorText;

it('removes addresses, credentials and authorisation values from error text', function (string $raw, string $kept, string $removed): void {
    // Catches: a provider error persisting a recipient address or a secret into the log.
    $clean = MailErrorText::sanitise($raw);

    expect($clean)->toContain($kept)->not->toContain($removed);
})->with([
    'address' => ['Inactive recipient <Person@Example.com> refused', 'refused', 'Person@Example.com'],
    'bearer header' => ['Authorization: Bearer sk_live_123 rejected', 'rejected', 'sk_live_123'],
    'basic header' => ['header Authorization=Basic dXNlcjpwYXNz failed', 'failed', 'dXNlcjpwYXNz'],
    'server token' => ['X-Postmark-Server-Token: 9f8e7d6c invalid', 'invalid', '9f8e7d6c'],
    'password pair' => ['smtp password="hunter2" wrong', 'wrong', 'hunter2'],
    'json api key' => ['Postmark said {"api_key":"abc123","Message":"denied"}', 'denied', 'abc123'],
    'json password' => ['{"password": "hunter2", "ok": false}', 'ok', 'hunter2'],
    'display name' => ['Refused "Ben Smith" <ben@example.com> and Ada Lovelace <ada@example.com> today', 'today', 'Smith'],
    'unquoted display name' => ['Refused: Ada Lovelace <ada@example.com> today', 'Refused', 'Lovelace'],
    'url credentials' => ['Could not reach smtp://mailer:s3cret@smtp.example.com:587', 'smtp.example.com', 's3cret'],
]);

it('cuts long error text to the configured length', function (): void {
    // Catches: unbounded error text (for example a full SMTP transcript) filling the column.
    config()->set('mail-log.error_max_length', 40);

    $clean = MailErrorText::sanitise(str_repeat('word ', 100));

    expect(mb_strlen($clean))->toBe(40)
        ->and($clean)->toEndWith('…');
});

it('never cuts error text past the length of its column', function (): void {
    // Catches: a configured limit above the column size making the write fail, which leaves the row stuck at sending.
    config()->set('mail-log.error_max_length', 5000);

    expect(mb_strlen(MailErrorText::sanitise(str_repeat('word ', 400))))->toBe(MailErrorText::COLUMN_LENGTH);
});
