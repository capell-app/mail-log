<?php

declare(strict_types=1);

namespace Capell\MailLog\Tests\Fixtures;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\HtmlString;

/**
 * Sign-in mail: its class name says login, so it counts as security mail.
 */
final class MailLogLoginCodeMailable extends Mailable
{
    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your sign-in code');
    }

    public function content(): Content
    {
        return new Content(htmlString: (new HtmlString('<p>Code</p>'))->toHtml());
    }
}
