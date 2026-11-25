<?php

declare(strict_types=1);

use Capell\Core\Models\InboundWebhookEvent;
use Capell\MailLog\Enums\MailLogRecipientKind;
use Capell\MailLog\Enums\MailLogStatus;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\MailLogRecipient;
use Capell\MailLog\Models\MailSuppression;
use Capell\MailLog\Models\OutboundMessageSource;
use Capell\MailLog\Tests\MailLogTestCase;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

const PE_RECIPIENT = 'reader@example.com';
const PE_MESSAGE_ID = 'msg-0001@example.com';
const PE_SOURCE_KEY = 'mailable|App\\Mail\\Newsletter|mail';

/**
 * A logged message that went to one recipient, as the log holds it once the mail transport accepted it.
 *
 * @param  array<string, mixed>  $attributes
 */
function peEntry(array $attributes = [], string $recipient = PE_RECIPIENT): MailLogEntry
{
    $entry = MailLogEntry::query()->create([
        'uuid' => (string) Str::uuid(),
        'mailer' => 'mailgun',
        'subject' => 'Newsletter',
        'status' => MailLogStatus::Sent,
        'provider_message_id' => PE_MESSAGE_ID,
        'source_key' => PE_SOURCE_KEY,
        'sent_at' => now(),
        ...$attributes,
    ]);
    $entry->recipients()->create(['kind' => MailLogRecipientKind::To, 'recipient_hash' => (string) MailLogRecipient::hashAddress($recipient)]);
    $entry->forceFill(['recipient_count' => 1])->save();

    return $entry;
}

function peSource(bool $track = false, string $class = 'App\\Mail\\Newsletter'): OutboundMessageSource
{
    return OutboundMessageSource::query()->create([
        'source_key' => 'mailable|' . $class . '|mail',
        'kind' => 'mailable',
        'source_class' => $class,
        'channel' => 'mail',
        'first_seen_at' => now(),
        'track_engagement' => $track,
    ]);
}

// ---- Mailgun ----------------------------------------------------------------------------------

const PE_MAILGUN_KEY = 'mailgun-signing-key';

/**
 * @param  array<string, mixed>  $eventData
 * @return array{signature: array{timestamp: string, token: string, signature: string}, 'event-data': array<string, mixed>}
 */
function peMailgunBody(string $event, array $eventData = [], ?string $key = PE_MAILGUN_KEY, ?int $timestamp = null): array
{
    $timestamp ??= time();
    $token = 'token-' . Str::random(10);

    return [
        'signature' => [
            'timestamp' => (string) $timestamp,
            'token' => $token,
            'signature' => hash_hmac('sha256', $timestamp . $token, $key ?? 'unused'),
        ],
        'event-data' => [
            'event' => $event,
            'id' => 'evt-' . Str::random(12),
            'timestamp' => (float) $timestamp,
            'recipient' => PE_RECIPIENT,
            'message' => ['headers' => ['message-id' => PE_MESSAGE_ID]],
            ...$eventData,
        ],
    ];
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function peMailgunPost(MailLogTestCase $test, array $body): TestResponse
{
    return $test->postJson(route('capell-mail-log.mailgun-webhook'), $body, ['Accept' => 'application/json']);
}

beforeEach(function (): void {
    config()->set('mail-log.mailgun.webhook_signing_key', PE_MAILGUN_KEY);
});

it('accepts a Mailgun delivery signed with the signing key and marks the message delivered', function (): void {
    // Catches: the Mailgun route or handler never applying a verified event.
    $entry = peEntry();

    peMailgunPost($this, peMailgunBody('delivered'))->assertAccepted();

    expect($entry->refresh()->status)->toBe(MailLogStatus::Delivered)->and($entry->delivered_at)->not->toBeNull();
});

it('refuses a Mailgun webhook signed with the wrong key, unsigned, or outside the replay window, and writes nothing', function (): void {
    // Catches: an unauthenticated or replayable path that lets anyone mark mail bounced or complained, which would suppress real recipients.
    $entry = peEntry();

    peMailgunPost($this, peMailgunBody('complained', key: 'a-different-key'))->assertStatus(400);

    $unsigned = peMailgunBody('complained');
    unset($unsigned['signature']);
    peMailgunPost($this, $unsigned)->assertStatus(400);

    peMailgunPost($this, peMailgunBody('complained', timestamp: time() - 3600))->assertStatus(400);

    expect($entry->refresh()->status)->toBe(MailLogStatus::Sent)
        ->and(InboundWebhookEvent::query()->count())->toBe(0)
        ->and(MailSuppression::query()->count())->toBe(0);
});

it('refuses every Mailgun webhook while no signing key is configured', function (): void {
    // Catches: an empty configured key signing the empty string, so a forged request with an empty key passes.
    config()->set('mail-log.mailgun.webhook_signing_key', '');

    $body = peMailgunBody('delivered', key: '');
    $body['signature']['signature'] = hash_hmac('sha256', $body['signature']['timestamp'] . $body['signature']['token'], '');

    peMailgunPost($this, $body)->assertStatus(400);

    expect(InboundWebhookEvent::query()->count())->toBe(0);
});

it('suppresses the recipient after a permanent Mailgun failure but not a temporary one', function (): void {
    // Catches: retrying mail to a dead address, or suppressing an address over a full mailbox Mailgun is still retrying.
    peEntry();

    peMailgunPost($this, peMailgunBody('failed', ['severity' => 'temporary']))->assertAccepted();

    expect(MailSuppression::query()->count())->toBe(0)
        ->and(MailLogEntry::query()->sole()->status)->toBe(MailLogStatus::Sent);

    peMailgunPost($this, peMailgunBody('failed', ['severity' => 'permanent', 'delivery-status' => ['description' => 'No such mailbox reader@example.com']]))->assertAccepted();

    $entry = MailLogEntry::query()->sole();

    expect($entry->status)->toBe(MailLogStatus::Bounced)
        ->and($entry->error)->not->toContain(PE_RECIPIENT)
        ->and(MailSuppression::query()->sole()->recipient_hash)->toBe(MailLogRecipient::hashAddress(PE_RECIPIENT));
});

it('matches a Mailgun message id the API returned wrapped in angle brackets', function (): void {
    // Catches: every Mailgun event missing its row because the API id and the webhook id differ by brackets.
    $entry = peEntry(['provider_message_id' => '<' . PE_MESSAGE_ID . '>']);

    peMailgunPost($this, peMailgunBody('delivered'))->assertAccepted();

    expect($entry->refresh()->status)->toBe(MailLogStatus::Delivered);
});

it('keeps a bounce when a Mailgun delivery report arrives after it', function (): void {
    // Catches: an out-of-order delivery report hiding a bounce.
    $entry = peEntry();

    peMailgunPost($this, peMailgunBody('failed', ['severity' => 'permanent']))->assertAccepted();
    peMailgunPost($this, peMailgunBody('delivered'))->assertAccepted();

    expect($entry->refresh()->status)->toBe(MailLogStatus::Bounced)->and($entry->delivered_at)->not->toBeNull();
});

it('suppresses only recipients the message went to, whoever the provider names', function (): void {
    // Catches: a provider event suppressing an address this site never mailed.
    peEntry();

    peMailgunPost($this, peMailgunBody('complained', ['recipient' => 'stranger@example.com']))->assertAccepted();

    expect(MailSuppression::query()->count())->toBe(0);
});

// ---- Opens and clicks ----------------------------------------------------------------------------

it('ignores opens and clicks unless the message source is switched on', function (): void {
    // Catches: engagement tracking being on by default, recording what recipients read without anyone choosing it.
    $entry = peEntry();
    $source = peSource(track: false);

    peMailgunPost($this, peMailgunBody('opened', ['ip' => '203.0.113.9', 'client-info' => ['user-agent' => 'Mozilla/5.0 Secret']]))->assertAccepted();
    peMailgunPost($this, peMailgunBody('clicked', ['url' => 'https://example.com/private-link']))->assertAccepted();

    expect($entry->refresh()->open_count)->toBe(0)->and($entry->opened_at)->toBeNull()->and($entry->click_count)->toBe(0);

    $source->forceFill(['track_engagement' => true])->save();

    peMailgunPost($this, peMailgunBody('opened', ['ip' => '203.0.113.9', 'client-info' => ['user-agent' => 'Mozilla/5.0 Secret']]))->assertAccepted();
    peMailgunPost($this, peMailgunBody('opened'))->assertAccepted();
    peMailgunPost($this, peMailgunBody('clicked', ['url' => 'https://example.com/private-link']))->assertAccepted();

    $entry->refresh();
    $stored = json_encode(InboundWebhookEvent::query()->get()->pluck('payload')->all(), JSON_THROW_ON_ERROR);

    expect($entry->open_count)->toBe(2)
        ->and($entry->opened_at)->not->toBeNull()
        ->and($entry->click_count)->toBe(1)
        ->and($entry->status)->toBe(MailLogStatus::Sent)
        ->and($stored)->not->toContain('203.0.113.9')
        ->and($stored)->not->toContain('Secret')
        ->and($stored)->not->toContain('private-link')
        ->and($stored)->not->toContain(PE_RECIPIENT);
});

it('never records opens for sign-in or security mail even when its source is switched on', function (): void {
    // Catches: a switch left on, or set directly in the database, tracking people reading their sign-in codes.
    $entry = peEntry(['source_key' => 'mailable|App\\Mail\\LoginCodeMail|mail']);
    peSource(track: true, class: 'App\\Mail\\LoginCodeMail');

    peMailgunPost($this, peMailgunBody('opened'))->assertAccepted();

    expect($entry->refresh()->open_count)->toBe(0);
});

it('records Postmark opens only for a source switched on, from the existing open fixture', function (): void {
    // Catches: the Postmark open event still being stored as ignored, or recorded for every source.
    config()->set('mail-log.postmark.webhook_username', 'postmark-hook');
    config()->set('mail-log.postmark.webhook_password', 'secret');
    $payload = (array) json_decode((string) file_get_contents(__DIR__ . '/../Fixtures/postmark/open.json'), true, flags: JSON_THROW_ON_ERROR);
    $headers = ['Authorization' => 'Basic ' . base64_encode('postmark-hook:secret'), 'Accept' => 'application/json'];
    $entry = peEntry(['provider_message_id' => (is_string($payload['MessageID'] ?? null) ? $payload['MessageID'] : ''), 'mailer' => 'postmark']);
    $source = peSource();

    $this->postJson(route('capell-mail-log.postmark-webhook'), $payload, $headers)->assertAccepted();
    expect($entry->refresh()->open_count)->toBe(0);

    $source->forceFill(['track_engagement' => true])->save();
    $payload['ReceivedAt'] = '2026-11-22T17:00:00Z';
    $this->postJson(route('capell-mail-log.postmark-webhook'), $payload, $headers)->assertAccepted();

    expect($entry->refresh()->open_count)->toBe(1);
});

// ---- Resend ----------------------------------------------------------------------------------

const PE_RESEND_SECRET = 'whsec_' . 'cmVzZW5kLXNlY3JldC1rZXktMTIzNDU2Nzg5MA==';

/**
 * @param  array<string, mixed>  $data
 * @return array{0: array<string, mixed>, 1: array<string, string>, 2: string}
 */
function peResendRequest(string $type, array $data = [], ?string $secret = PE_RESEND_SECRET, ?int $timestamp = null): array
{
    $timestamp ??= time();
    $id = 'msg_' . Str::random(12);
    $body = ['type' => $type, 'created_at' => gmdate('c', $timestamp), 'data' => ['email_id' => PE_MESSAGE_ID, 'to' => [PE_RECIPIENT], ...$data]];
    $content = json_encode($body, JSON_THROW_ON_ERROR);
    $key = (string) base64_decode(substr($secret ?? PE_RESEND_SECRET, 6), true);
    $signature = base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $content, $key, true));

    return [$body, ['svix-id' => $id, 'svix-timestamp' => (string) $timestamp, 'svix-signature' => 'v1,' . $signature, 'Accept' => 'application/json'], $content];
}

/**
 * @param  array<string, string>  $headers
 * @return array<string, string>
 */
function peServerVars(array $headers): array
{
    $server = [];

    foreach ($headers as $name => $value) {
        $key = strtoupper(str_replace('-', '_', $name));
        $server[in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_' . $key] = $value;
    }

    return $server;
}

/**
 * @param  array{0: array<string, mixed>, 1: array<string, string>, 2: string}  $request
 * @return TestResponse<Response>
 */
function peResendPost(MailLogTestCase $test, array $request): TestResponse
{
    return $test->call('POST', route('capell-mail-log.resend-webhook'), [], [], [], peServerVars($request[1] + ['Content-Type' => 'application/json']), $request[2]);
}

it('accepts a Resend webhook with a valid Svix signature and refuses a forged or stale one', function (): void {
    // Catches: Resend events applied without checking the Svix signature or its timestamp.
    config()->set('mail-log.resend.webhook_secret', PE_RESEND_SECRET);
    $entry = peEntry(['mailer' => 'resend']);

    peResendPost($this, peResendRequest('email.delivered', secret: 'whsec_' . base64_encode('another-secret')))->assertStatus(400);
    peResendPost($this, peResendRequest('email.delivered', timestamp: time() - 3600))->assertStatus(400);

    $unsigned = peResendRequest('email.delivered');
    unset($unsigned[1]['svix-signature']);
    peResendPost($this, $unsigned)->assertStatus(400);

    expect($entry->refresh()->status)->toBe(MailLogStatus::Sent);

    peResendPost($this, peResendRequest('email.delivered'))->assertAccepted();

    expect($entry->refresh()->status)->toBe(MailLogStatus::Delivered);
});

it('suppresses the recipient after a permanent Resend bounce or a complaint but not a transient bounce', function (): void {
    // Catches: transient bounces suppressing real people, or permanent bounces and complaints not suppressing.
    config()->set('mail-log.resend.webhook_secret', PE_RESEND_SECRET);
    $entry = peEntry(['mailer' => 'resend']);

    peResendPost($this, peResendRequest('email.bounced', ['bounce' => ['type' => 'Transient', 'message' => 'Mailbox full']]))->assertAccepted();
    expect(MailSuppression::query()->count())->toBe(0)->and($entry->refresh()->status)->toBe(MailLogStatus::Bounced);

    peResendPost($this, peResendRequest('email.bounced', ['bounce' => ['type' => 'Permanent', 'message' => 'No such user']]))->assertAccepted();
    expect(MailSuppression::query()->sole()->reason->value)->toBe('bounce');

    MailSuppression::query()->delete();
    peResendPost($this, peResendRequest('email.complained'))->assertAccepted();

    expect(MailSuppression::query()->sole()->reason->value)->toBe('complaint')->and($entry->refresh()->status)->toBe(MailLogStatus::Complained);
});

// ---- SES via SNS -----------------------------------------------------------------------------------

const PE_SNS_CERT_URL = 'https://sns.eu-west-1.amazonaws.com/SimpleNotificationService-test.pem';
const PE_SNS_TOPIC = 'arn:aws:sns:eu-west-1:123456789012:ses-events';

/**
 * @return array{private: OpenSSLAsymmetricKey, certificate: string}
 */
function peSnsKeyPair(): array
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $csr = $key === false ? false : openssl_csr_new(['commonName' => 'sns.amazonaws.com'], $key);

    if ($key === false || ! $csr instanceof OpenSSLCertificateSigningRequest) {
        throw new RuntimeException('Could not create a test certificate request.');
    }

    $certificate = openssl_csr_sign($csr, null, $key, 1);

    if ($certificate === false) {
        throw new RuntimeException('Could not sign the test certificate.');
    }

    openssl_x509_export($certificate, $pem);

    return ['private' => $key, 'certificate' => $pem];
}

/**
 * @param  array<string, mixed>  $message
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function peSnsBody(array $message, OpenSSLAsymmetricKey $key, array $overrides = []): array
{
    $body = [
        'Type' => 'Notification',
        'MessageId' => 'sns-' . Str::random(12),
        'TopicArn' => PE_SNS_TOPIC,
        'Message' => json_encode($message, JSON_THROW_ON_ERROR),
        'Timestamp' => gmdate('Y-m-d\TH:i:s.000\Z'),
        'SignatureVersion' => '2',
        'SigningCertURL' => PE_SNS_CERT_URL,
        ...$overrides,
    ];

    $string = '';
    foreach (['Message', 'MessageId', 'Subject', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'] as $field) {
        if (isset($body[$field])) {
            $string .= $field . "\n" . (is_scalar($body[$field]) ? (string) $body[$field] : '') . "\n";
        }
    }

    openssl_sign($string, $signature, $key, OPENSSL_ALGO_SHA256);
    $body['Signature'] = $overrides['Signature'] ?? base64_encode($signature);

    return $body;
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function peSesPost(MailLogTestCase $test, array $body): TestResponse
{
    return $test->call('POST', route('capell-mail-log.ses-webhook'), [], [], [], ['CONTENT_TYPE' => 'text/plain; charset=UTF-8', 'HTTP_ACCEPT' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
}

it('accepts an SES event signed by the SNS certificate and refuses a forged, wrong-topic or foreign-certificate one', function (): void {
    // Catches: SNS messages applied on a signature that proves nothing: any AWS account can post a validly signed message to this URL.
    config()->set('mail-log.ses.topic_arns', [PE_SNS_TOPIC]);
    $genuine = peSnsKeyPair();
    $forger = peSnsKeyPair();
    Http::fake([PE_SNS_CERT_URL => Http::response($genuine['certificate'])]);
    $entry = peEntry(['mailer' => 'ses']);
    $delivery = ['eventType' => 'Delivery', 'mail' => ['messageId' => PE_MESSAGE_ID], 'delivery' => ['timestamp' => '2026-11-23T10:00:00.000Z', 'recipients' => [PE_RECIPIENT]]];

    // Signed by a key that is not the published certificate.
    peSesPost($this, peSnsBody($delivery, $forger['private']))->assertStatus(400);
    // A valid signature from a topic this site never subscribed.
    peSesPost($this, peSnsBody($delivery, $genuine['private'], ['TopicArn' => 'arn:aws:sns:eu-west-1:999999999999:attacker']))->assertStatus(400);
    // A certificate hosted anywhere but Amazon SNS.
    peSesPost($this, peSnsBody($delivery, $forger['private'], ['SigningCertURL' => 'https://attacker.example.com/cert.pem']))->assertStatus(400);
    Http::assertNotSent(static fn ($request): bool => str_contains($request->url(), 'attacker.example.com'));
    // A body changed after signing.
    $tampered = peSnsBody($delivery, $genuine['private']);
    $tampered['Message'] = str_replace('Delivery', 'Bounce', (is_string($tampered['Message'] ?? null) ? $tampered['Message'] : ''));
    peSesPost($this, $tampered)->assertStatus(400);
    // No signature at all.
    $unsigned = peSnsBody($delivery, $genuine['private']);
    unset($unsigned['Signature']);
    peSesPost($this, $unsigned)->assertStatus(400);

    expect($entry->refresh()->status)->toBe(MailLogStatus::Sent)->and(InboundWebhookEvent::query()->count())->toBe(0);

    peSesPost($this, peSnsBody($delivery, $genuine['private']))->assertAccepted();

    expect($entry->refresh()->status)->toBe(MailLogStatus::Delivered);
});

it('refuses every SES webhook while no topic is configured', function (): void {
    // Catches: an unconfigured site accepting any validly signed SNS message.
    config()->set('mail-log.ses.topic_arns', []);
    $pair = peSnsKeyPair();
    Http::fake([PE_SNS_CERT_URL => Http::response($pair['certificate'])]);

    peSesPost($this, peSnsBody(['eventType' => 'Delivery', 'mail' => ['messageId' => PE_MESSAGE_ID]], $pair['private']))->assertStatus(400);

    expect(InboundWebhookEvent::query()->count())->toBe(0);
});

it('keeps the SES replay window to an hour however large the configured tolerance is', function (): void {
    // Catches: a mistyped or inflated tolerance reopening replay of old signed SNS messages, which Mailgun and Resend already cap.
    config()->set('mail-log.ses.topic_arns', [PE_SNS_TOPIC]);
    config()->set('mail-log.ses.webhook_tolerance_seconds', 10 * 365 * 86400);
    $pair = peSnsKeyPair();
    Http::fake([PE_SNS_CERT_URL => Http::response($pair['certificate'])]);
    $entry = peEntry(['mailer' => 'ses']);

    $delivery = ['eventType' => 'Delivery', 'mail' => ['messageId' => PE_MESSAGE_ID]];

    peSesPost($this, peSnsBody($delivery, $pair['private'], ['Timestamp' => gmdate('Y-m-d\TH:i:s.000\Z', time() - 2 * 86400)]))->assertStatus(400);

    expect($entry->refresh()->status)->toBe(MailLogStatus::Sent)->and(InboundWebhookEvent::query()->count())->toBe(0);
});

it('suppresses every recipient of a permanent SES bounce that the message went to', function (): void {
    // Catches: SES bounces naming several recipients suppressing only the first, or a transient bounce suppressing anyone.
    config()->set('mail-log.ses.topic_arns', [PE_SNS_TOPIC]);
    $pair = peSnsKeyPair();
    Http::fake([PE_SNS_CERT_URL => Http::response($pair['certificate'])]);
    $entry = peEntry(['mailer' => 'ses']);
    $entry->recipients()->create(['kind' => MailLogRecipientKind::Cc, 'recipient_hash' => (string) MailLogRecipient::hashAddress('second@example.com')]);

    $bounce = static fn (string $type): array => ['eventType' => 'Bounce', 'mail' => ['messageId' => PE_MESSAGE_ID], 'bounce' => ['bounceType' => $type, 'bounceSubType' => 'General', 'timestamp' => '2026-11-23T10:00:00.000Z', 'bouncedRecipients' => [['emailAddress' => PE_RECIPIENT, 'diagnosticCode' => 'smtp; 550 5.1.1 user unknown'], ['emailAddress' => 'second@example.com'], ['emailAddress' => 'stranger@example.com']]]];

    peSesPost($this, peSnsBody($bounce('Transient'), $pair['private']))->assertAccepted();
    expect(MailSuppression::query()->count())->toBe(0);

    peSesPost($this, peSnsBody($bounce('Permanent'), $pair['private']))->assertAccepted();

    expect(MailSuppression::query()->count())->toBe(2)
        ->and($entry->refresh()->status)->toBe(MailLogStatus::Bounced)
        ->and(json_encode(InboundWebhookEvent::query()->get()->pluck('payload')->all(), JSON_THROW_ON_ERROR))->not->toContain('reader@')->not->toContain('second@')->not->toContain('stranger@');
});

it('confirms an SNS subscription only from a configured topic and an Amazon address', function (): void {
    // Catches: the confirmation handler fetching any URL a signed message names.
    config()->set('mail-log.ses.topic_arns', [PE_SNS_TOPIC]);
    $pair = peSnsKeyPair();
    $confirm = 'https://sns.eu-west-1.amazonaws.com/?Action=ConfirmSubscription&Token=abc';
    Http::fake([PE_SNS_CERT_URL => Http::response($pair['certificate']), $confirm => Http::response('ok')]);

    peSesPost($this, peSnsBody(['hello' => 'world'], $pair['private'], ['Type' => 'SubscriptionConfirmation', 'Token' => 'abc', 'SubscribeURL' => 'https://attacker.example.com/confirm']))->assertAccepted();
    Http::assertNotSent(static fn ($request): bool => str_contains($request->url(), 'attacker.example.com'));

    peSesPost($this, peSnsBody(['hello' => 'world'], $pair['private'], ['Type' => 'SubscriptionConfirmation', 'Token' => 'abc', 'SubscribeURL' => $confirm]))->assertAccepted();

    Http::assertSent(static fn ($request): bool => $request->url() === $confirm);
});
