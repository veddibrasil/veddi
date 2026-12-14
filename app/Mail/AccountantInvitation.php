<?php

namespace App\Mail;

use App\Models\Company;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Convite do contador: link para definir a senha (sem senha no e-mail) e o que ele vai encontrar. */
class AccountantInvitation extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        public Company $company,
        public string $url,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->company->name.' convidou você para o financeiro no Veddi');
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.accountant-invitation',
        );
    }
}
