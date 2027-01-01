<?php

declare(strict_types=1);

use Capell\PrivacyCenter\Notifications\PrivacyRequestVerificationNotification;
use Filament\Auth\MultiFactor\Email\Notifications\VerifyEmailAuthentication;
use Filament\Auth\Notifications\NoticeOfEmailChangeRequest;
use Filament\Auth\Notifications\VerifyEmailChange;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;

return [
    // The table that holds one row per outgoing message.
    'table_name' => 'mail_log_entries',

    // The table that holds the keyed hash of each recipient of a message.
    'recipients_table_name' => 'mail_log_recipients',

    // The table that lists every kind of message the site can send, on any channel, with when it was first seen.
    'sources_table_name' => 'outbound_message_sources',

    // Recipients whose mail complained or hard-bounced, held as the keyed hash only. Sending skips them.
    'suppressions_table_name' => 'mail_log_suppressions',

    // How far a signed webhook timestamp may be from now, in seconds, for Mailgun and Resend.
    'webhook_tolerance_seconds' => 300,

    'engagement' => [
        // Opens and clicks are recorded only for a source switched on in the message catalogue, and never for these classes
        // (or their subclasses). Laravel's password reset and address verification notifications are always included, and so
        // is any class whose name says password, reset, verify, login, code, two-factor, magic link, confirm address or security.
        'security_sources' => [],
    ],

    // The table that keeps messages the circuit breaker held back, encrypted, until an administrator releases or discards them.
    'held_messages_table_name' => 'outbound_held_messages',

    // The table that records which message sources are held, and whether all outbound messages are paused.
    'breakers_table_name' => 'outbound_message_breakers',

    // The circuit breaker stops a source that suddenly sends far more than usual, such as injected code sending spam.
    // Its messages are held, never dropped, and administrators are told at once. Counts are per rolling hour.
    'breaker' => [
        'enabled' => env('CAPELL_MAIL_LOG_BREAKER_ENABLED', true),

        // Any one source may send this many messages an hour before it is held.
        'source_hourly_limit' => 500,

        // A source is also held when it sends more than this multiple of its usual hourly rate, and at least the floor.
        'spike_multiplier' => 10.0,
        'spike_floor' => 50,

        // Raw mail with no class behind it, and sources first seen within the last day, are held much sooner.
        'suspicious_hourly_limit' => 20,
        'new_source_hours' => 24,

        // Across every source together. Past this, every message is held except sign-in and security mail.
        'global_hourly_limit' => 5000,

        // Sign-in and security notifications have their own, higher hourly limit, so a flood of
        // password reset requests from a public form does not easily hold everyone's reset mail.
        'security_hourly_limit' => 2000,

        // Per-source hourly limits, keyed by the source key shown in the message catalogue.
        'source_limits' => [],

        // Sign-in and security messages. They are held only when their own source trips, never by the global
        // pause or the global limit, so one attack cannot stop password resets everywhere.
        'security_critical_sources' => [
            ResetPassword::class,
            VerifyEmail::class,
            Filament\Auth\Notifications\ResetPassword::class,
            Filament\Auth\Notifications\VerifyEmail::class,
            NoticeOfEmailChangeRequest::class,
            VerifyEmailChange::class,
            VerifyEmailAuthentication::class,
            PrivacyRequestVerificationNotification::class,
        ],

        // In-app channels that never leave the site are not counted or held.
        'exempt_channels' => ['database', 'broadcast'],

        // Where to tell administrators, besides the admin panel, when messages are held. A route is skipped while its
        // own channel is the one being held. The Slack value is an incoming webhook URL.
        'alerts' => [
            'mail_to' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('CAPELL_MAIL_LOG_BREAKER_ALERT_MAIL', ''))))),
            'slack_webhook_url' => env('CAPELL_MAIL_LOG_BREAKER_ALERT_SLACK_WEBHOOK'),
        ],
    ],

    // Per-source health monitoring. Rates are percentages of the messages the source sent in the window. A source is only
    // judged once it has sent at least `min_sample` messages in the window, so a handful of messages never raises an alert.
    // Each source can override the limits in the message catalogue.
    'health' => [
        'enabled' => env('CAPELL_MAIL_LOG_HEALTH_ENABLED', true),

        'window_hours' => 24,
        'min_sample' => 20,

        // Percentages. Providers suggest keeping bounces under 5% and spam complaints under 0.1%.
        'bounce_rate' => 5.0,
        'complaint_rate' => 0.1,
        'failure_rate' => 10.0,

        // A source that sent at least `silence_min_daily_average` messages a day over the `silence_lookback_days` before
        // it went quiet is silent when it has sent nothing for `silence_after_hours`. Set a source's silence hours to 0
        // to stop watching it for silence.
        'silence_after_hours' => 24,
        'silence_min_daily_average' => 5,
        'silence_lookback_days' => 7,

        // The administrator notification group that receives alerts and recovery notices.
        'notification_group' => 'mail_log_health_alerts',
    ],

    // Recipient addresses are stored only as a keyed hash, so a leaked table cannot be reversed with a list of known addresses.
    'hash_secret' => env('CAPELL_MAIL_LOG_HASH_SECRET', env('APP_KEY')),

    // Error text kept for a failed message is cut to this many characters after addresses and credentials are removed.
    'error_max_length' => 500,

    // A message the mailer never confirmed sending is marked failed by the daily clean-up once it is this old.
    'unconfirmed_after_minutes' => 60,

    // Mail fallback needs no setting here. In config/mail.php add a mailer that uses the capell-fallback driver and
    // name two mailers you already define, for example:
    //     'resilient' => ['transport' => 'capell-fallback', 'primary' => 'postmark', 'fallback' => 'sendmail'],
    // then set MAIL_MAILER=resilient. When the primary throws a transport error the message is sent again through
    // the fallback, and the Mail log records which mailer delivered it. A mailer with no fallback rethrows the error.

    'postmark' => [
        // Postmark signs nothing, so its webhook is authenticated with the Basic-auth credentials set on the webhook.
        // Requests are refused until both values are set.
        'webhook_path' => 'capell/webhooks/mail-log/postmark',
        'webhook_username' => env('MAIL_LOG_POSTMARK_WEBHOOK_USERNAME'),
        'webhook_password' => env('MAIL_LOG_POSTMARK_WEBHOOK_PASSWORD'),
        'webhook_requests_per_minute' => 300,
    ],

    'mailgun' => [
        // The HTTP webhook signing key from Mailgun's dashboard. Requests are refused until it is set.
        'webhook_path' => 'capell/webhooks/mail-log/mailgun',
        'webhook_signing_key' => env('MAIL_LOG_MAILGUN_SIGNING_KEY'),
        'webhook_requests_per_minute' => 300,
    ],

    'ses' => [
        // SES publishes events to an SNS topic, which posts to this path. Only the topics listed here are accepted.
        'webhook_path' => 'capell/webhooks/mail-log/ses',
        'topic_arns' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('MAIL_LOG_SES_TOPIC_ARNS', ''))))),
        'webhook_tolerance_seconds' => 3600,
        'webhook_requests_per_minute' => 300,
    ],

    'resend' => [
        // The signing secret (starts whsec_) from Resend's webhook settings. Requests are refused until it is set.
        'webhook_path' => 'capell/webhooks/mail-log/resend',
        'webhook_secret' => env('MAIL_LOG_RESEND_WEBHOOK_SECRET'),
        'webhook_requests_per_minute' => 300,
    ],
];
