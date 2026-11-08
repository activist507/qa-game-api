<?php

namespace App\Mail;

use App\Models\ContactMessage;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Tells the team a message arrived on the contact page. */
class ContactReceived extends Mailable
{
    public function __construct(public ContactMessage $contact)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'New contact message from '.$this->contact->name,
            replyTo: [$this->contact->email],
        );
    }

    public function content(): Content
    {
        $c = $this->contact;
        $html = '<p><strong>'.e($c->name).'</strong> ('.e($c->email).') wrote:</p><p>'.nl2br(e($c->message)).'</p>';

        return new Content(htmlString: $html);
    }
}
