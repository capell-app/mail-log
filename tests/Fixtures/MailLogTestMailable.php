<?php

declare(strict_types=1);

namespace Capell\MailLog\Tests\Fixtures;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\HtmlString;

final class MailLogTestMailable extends Mailable
{
    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Invoice ready');
    }

    public function content(): Content
    {
        return new Content(htmlString: (new HtmlString('<p>Invoice body</p>'))->toHtml());
    }
}
