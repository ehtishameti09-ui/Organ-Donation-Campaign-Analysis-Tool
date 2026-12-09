<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class OutcomeAppointmentNoticeMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public array $details) {}

    public function build(): self
    {
        return $this
            ->subject($this->details['subject'])
            ->view('emails.outcome-follow-up-appointment')
            ->text('emails.outcome-follow-up-appointment-text');
    }
}
