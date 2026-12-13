<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** An Ordermentum order that can't be filled as sent (OrdermentumAlerts). Nothing is changed by it. */
class OrdermentumAlertMail extends Mailable
{
    /** @param  array<string, list<string>>  $lists  heading => items */
    public function __construct(public string $heading, public string $intro, public array $lists) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->heading);
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.ordermentum-alert', with: ['url' => route('sync.index')]);
    }
}
