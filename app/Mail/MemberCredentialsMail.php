<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * A secure link sent by an administrator: either a first sign-in invite or a
 * forced password reset.
 */
class MemberCredentialsMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $firstName,
        public string $url,
        public int $expiresInMinutes,
        public bool $isInvite,
    ) {
    }

    public function envelope(): Envelope
    {
        $brand = config('iconic.brand.name');

        return new Envelope(
            subject: $this->isInvite ? "Your {$brand} login invite" : "Reset your {$brand} password",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.member-credentials',
        );
    }
}
