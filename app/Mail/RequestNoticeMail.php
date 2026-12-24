<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Every client-request email: a heading, what happened, the words somebody
 * wrote if they wrote any, and the link to the request. The wording is
 * RequestNotifier's. Sent in the request, after its commit; nothing is queued.
 */
final class RequestNoticeMail extends Mailable
{
    use Queueable, SerializesModels;

    /** Every value is plain text, escaped by the template. */
    public function __construct(
        public readonly string $subjectLine,
        public readonly string $heading,
        public readonly string $summary,
        public readonly ?string $quote,
        public readonly string $requestUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function content(): Content
    {
        return new Content(view: 'requests.notice-email');
    }
}
