<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class VolunteerDecisionMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, string>  $bullets
     */
    public function __construct(
        public readonly User $volunteer,
        public readonly string $decision,
        public readonly array $bullets = [],
    ) {}

    public function envelope(): Envelope
    {
        $subject = $this->decision === User::STATUS_APPROVED
            ? 'Your E-Sagip Volunteer Application Was Approved'
            : 'Action Needed: Update & Resubmit Your E-Sagip Volunteer Application';

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.volunteer-decision',
        );
    }
}
