<?php

declare(strict_types=1);

use Capell\MailLog\Webhooks\MailgunMailLogWebhookProvider;
use Capell\MailLog\Webhooks\PostmarkMailLogWebhookProvider;
use Capell\MailLog\Webhooks\ResendMailLogWebhookProvider;
use Capell\MailLog\Webhooks\SesMailLogWebhookProvider;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;

Route::capellWebhook(
    Config::string('mail-log.postmark.webhook_path', 'capell/webhooks/mail-log/postmark'),
    PostmarkMailLogWebhookProvider::class,
    perMinute: max(1, Config::integer('mail-log.postmark.webhook_requests_per_minute', 300)),
)->name('capell-mail-log.postmark-webhook');

Route::capellWebhook(
    Config::string('mail-log.mailgun.webhook_path', 'capell/webhooks/mail-log/mailgun'),
    MailgunMailLogWebhookProvider::class,
    perMinute: max(1, Config::integer('mail-log.mailgun.webhook_requests_per_minute', 300)),
)->name('capell-mail-log.mailgun-webhook');

Route::capellWebhook(
    Config::string('mail-log.ses.webhook_path', 'capell/webhooks/mail-log/ses'),
    SesMailLogWebhookProvider::class,
    perMinute: max(1, Config::integer('mail-log.ses.webhook_requests_per_minute', 300)),
)->name('capell-mail-log.ses-webhook');

Route::capellWebhook(
    Config::string('mail-log.resend.webhook_path', 'capell/webhooks/mail-log/resend'),
    ResendMailLogWebhookProvider::class,
    perMinute: max(1, Config::integer('mail-log.resend.webhook_requests_per_minute', 300)),
)->name('capell-mail-log.resend-webhook');
