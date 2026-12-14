<?php

namespace App\Mail;

use App\Models\Company;
use App\Models\FinanceAccountingPackage;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Aviso de que o pacote mensal do contador ficou pronto. Sem anexo e sem valores: o download exige login. */
class AccountingPackageReady extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        public Company $company,
        public FinanceAccountingPackage $package,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Pacote do contador de '.$this->package->month->format('m/Y').' pronto',
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.accounting-package-ready');
    }
}
