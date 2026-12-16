<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ContactMessageReceived extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable, SerializesModels;

    /** @param array<string, string|null> $messageData */
    public function __construct(public readonly array $messageData)
    {
        $this->onConnection('database');
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            replyTo: [new Address($this->messageData['email'])],
            subject: 'Mensagem pelo site da CRCN',
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.contact-message');
    }
}
