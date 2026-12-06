<?php

// Modified by GIA Consulting: GIA RD remote management, email alerts.

namespace App\Services\Mgmt\Mail;

use App\Models\MgmtAlertRule;
use App\Services\Mgmt\AlertService;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

/** Daily digest of one rule's events. */
class AlertDigestMail extends Mailable
{
    public function __construct(public MgmtAlertRule $rule, public Collection $events) {}

    public function envelope(): Envelope
    {
        [$address, $name] = AlertService::fromAddress();

        return new Envelope(
            from: $address !== '' ? new Address($address, $name) : null,
            subject: trim(config('mgmt.mail.subject_prefix', '[GIA RD]').' '.__('mgmt.digest_subject', [
                'rule' => $this->rule->name, 'count' => $this->events->count(),
            ])),
        );
    }

    public function content(): Content
    {
        return new Content(view: 'mgmt.mail.digest', with: [
            'rule' => $this->rule,
            'events' => $this->events,
            'svc' => app(AlertService::class),
        ]);
    }
}
