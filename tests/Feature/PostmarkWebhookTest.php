<?php

declare(strict_types=1);

use Capell\Core\Models\InboundWebhookEvent;
use Capell\MailLog\Enums\MailLogStatus;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Tests\MailLogTestCase;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

const MAIL_LOG_POSTMARK_MESSAGE_ID = '883953f4-6105-42a2-a16a-77a8eac79483';

beforeEach(function (): void {
    config()->set('mail-log.postmark.webhook_username', 'postmark-hook');
    config()->set('mail-log.postmark.webhook_password', 'correct horse battery staple');
});

/**
 * @return array<array-key, mixed>
 */
function postmarkFixture(string $name): array
{
    $payload = json_decode((string) file_get_contents(__DIR__ . '/../Fixtures/postmark/' . $name . '.json'), true, flags: JSON_THROW_ON_ERROR);

    if (! is_array($payload)) {
        throw new UnexpectedValueException(sprintf('The %s Postmark fixture is not a JSON object.', $name));
    }

    return $payload;
}

/**
 * @param  array<array-key, mixed>  $payload
 * @return TestResponse<Response>
 */
function postPostmarkWebhook(MailLogTestCase $test, array $payload, ?string $username = 'postmark-hook', ?string $password = 'correct horse battery staple'): TestResponse
{
    $headers = ['Accept' => 'application/json'];

    if ($username !== null && $password !== null) {
        $headers['Authorization'] = 'Basic ' . base64_encode($username . ':' . $password);
    }

    return $test->postJson(route('capell-mail-log.postmark-webhook'), $payload, $headers);
}

function sentPostmarkEntry(): MailLogEntry
{
    return MailLogEntry::query()->create([
        'uuid' => (string) Str::uuid(),
        'mailer' => 'postmark',
        'subject' => 'Your sign-in code',
        'status' => MailLogStatus::Sent,
        'provider_message_id' => MAIL_LOG_POSTMARK_MESSAGE_ID,
        'sent_at' => now(),
    ]);
}

it('marks the matching message delivered from an authenticated Postmark delivery webhook', function (): void {
    // Catches: the webhook route or handler not updating the row Postmark reports on.
    $entry = sentPostmarkEntry();

    postPostmarkWebhook($this, postmarkFixture('delivery'))->assertAccepted();

    $entry->refresh();

    expect($entry->status)->toBe(MailLogStatus::Delivered)
        ->and($entry->delivered_at?->toIso8601String())->toBe('2026-11-22T16:33:54+00:00');
});

it('records a bounce with a sanitised reason and keeps no address or content from the payload', function (): void {
    // Catches: storing the bounced address, SMTP details or message dump Postmark sends with a bounce.
    $entry = sentPostmarkEntry();

    postPostmarkWebhook($this, postmarkFixture('bounce'))->assertAccepted();

    $entry->refresh();
    $stored = json_encode(InboundWebhookEvent::query()->sole()->payload, JSON_THROW_ON_ERROR);

    expect($entry->status)->toBe(MailLogStatus::Bounced)
        ->and($entry->bounced_at)->not->toBeNull()
        ->and($entry->error)->toContain('HardBounce')
        ->and($entry->error)->toContain('unable to deliver')
        ->and($entry->error)->not->toContain('john@example.com')
        ->and($stored)->not->toContain('john@example.com')
        ->and($stored)->not->toContain('4F7Q-SECRET-CODE')
        ->and($stored)->not->toContain('550 5.1.1');
});

it('records a spam complaint', function (): void {
    // Catches: complaints being dropped, which hides why Postmark stops sending to an address.
    $entry = sentPostmarkEntry();

    postPostmarkWebhook($this, postmarkFixture('spam-complaint'))->assertAccepted();

    expect($entry->refresh()->status)->toBe(MailLogStatus::Complained)
        ->and($entry->complained_at)->not->toBeNull();
});

it('keeps a bounce when the delivery report arrives after it', function (): void {
    // Catches: an out-of-order delivery webhook overwriting a recorded bounce.
    $entry = sentPostmarkEntry();

    postPostmarkWebhook($this, postmarkFixture('bounce'))->assertAccepted();
    postPostmarkWebhook($this, postmarkFixture('delivery'))->assertAccepted();

    $entry->refresh();

    expect($entry->status)->toBe(MailLogStatus::Bounced)
        ->and($entry->delivered_at)->not->toBeNull();
});

it('keeps the complaint reason when a bounce arrives after the complaint', function (): void {
    // Catches: a weaker, later outcome rewriting the reason shown beside a stronger status.
    $entry = sentPostmarkEntry();

    postPostmarkWebhook($this, postmarkFixture('spam-complaint'))->assertAccepted();
    $complaintReason = $entry->refresh()->error;
    postPostmarkWebhook($this, postmarkFixture('bounce'))->assertAccepted();

    $entry->refresh();

    expect($entry->status)->toBe(MailLogStatus::Complained)
        ->and($entry->bounced_at)->not->toBeNull()
        ->and($complaintReason)->not->toBeNull()
        ->and($entry->error)->toBe($complaintReason);
});

it('rejects a request with the wrong password and writes nothing', function (): void {
    // Catches: an unauthenticated write path that lets anyone mark mail delivered or bounced.
    $entry = sentPostmarkEntry();

    postPostmarkWebhook($this, postmarkFixture('bounce'), password: 'wrong')->assertStatus(400);

    expect($entry->refresh()->status)->toBe(MailLogStatus::Sent)
        ->and(InboundWebhookEvent::query()->count())->toBe(0);
});

it('rejects a request with no credentials and writes nothing', function (): void {
    // Catches: credentials being optional.
    $entry = sentPostmarkEntry();

    postPostmarkWebhook($this, postmarkFixture('delivery'), username: null, password: null)->assertStatus(400);

    expect($entry->refresh()->status)->toBe(MailLogStatus::Sent)
        ->and(InboundWebhookEvent::query()->count())->toBe(0);
});

it('rejects every request while the webhook credentials are not configured', function (): void {
    // Catches: empty configured credentials matching an empty Basic-auth header.
    config()->set('mail-log.postmark.webhook_username', '');
    config()->set('mail-log.postmark.webhook_password', '');
    $entry = sentPostmarkEntry();

    postPostmarkWebhook($this, postmarkFixture('delivery'), username: '', password: '')->assertStatus(400);

    expect($entry->refresh()->status)->toBe(MailLogStatus::Sent)
        ->and(InboundWebhookEvent::query()->count())->toBe(0);
});

it('rejects an authenticated body without a record type or message id', function (): void {
    // Catches: a malformed body creating an event the handler cannot apply.
    postPostmarkWebhook($this, ['RecordType' => 'Delivery'])->assertStatus(400);

    expect(InboundWebhookEvent::query()->count())->toBe(0);
});

it('acknowledges a redelivered event once without applying it twice', function (): void {
    // Catches: Postmark retries creating duplicate events.
    sentPostmarkEntry();

    postPostmarkWebhook($this, postmarkFixture('delivery'))->assertAccepted();
    postPostmarkWebhook($this, postmarkFixture('delivery'))->assertOk()->assertJson(['duplicate' => true]);

    expect(InboundWebhookEvent::query()->count())->toBe(1);
});

it('stores an event type the log does not act on as ignored without touching the row', function (): void {
    // Catches: an unrelated Postmark event type (opens and clicks are handled, gated per source) being applied as a status change.
    $entry = sentPostmarkEntry();

    postPostmarkWebhook($this, [...postmarkFixture('open'), 'RecordType' => 'SubscriptionChange'])->assertAccepted();

    expect($entry->refresh()->status)->toBe(MailLogStatus::Sent)
        ->and(InboundWebhookEvent::query()->sole()->handler)->toBeNull();
});

it('accepts an event for a message the log never recorded', function (): void {
    // Catches: mail sent before installation making Postmark retry forever.
    postPostmarkWebhook($this, postmarkFixture('delivery'))->assertAccepted();

    expect(MailLogEntry::query()->count())->toBe(0);
});
