<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class ReportMail extends Mailable
{
    /** @param  array<array<string, mixed>>  $sections  see App\Services\Report */
    public function __construct(public array $sections) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: config('app.name').' report, '.now(config('report.timezone'))->format('Y-m-d'));
    }

    public function content(): Content
    {
        return new Content(view: 'mail.report', text: 'mail.report-text', with: [
            'created' => now(config('report.timezone'))->format('Y-m-d H:i T'),
        ]);
    }
}
