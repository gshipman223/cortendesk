<?php

// Modified by GIA Consulting: GIA RD remote management, email alerts.

namespace App\Services\Mgmt\Mail;

use App\Console\Commands\CheckDeviceNotifications;
use App\Models\MgmtAlertEvent;
use App\Models\MgmtAlertRule;
use App\Services\Mgmt\AlertService;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * "[GIA RD] <device> - <alert>". Synchronous, like every mailable in this
 * console (no queue worker runs in the container).
 */
class AlertMail extends Mailable
{
    public function __construct(public MgmtAlertEvent $event, public MgmtAlertRule $rule, public bool $recovery = false) {}

    public function envelope(): Envelope
    {
        [$address, $name] = AlertService::fromAddress();
        $device = $this->event->device;
        $label = $device ? CheckDeviceNotifications::deviceLabel($device) : __('mgmt.console');
        $alert = AlertService::typeLabel($this->event->type).($this->recovery ? ' - '.__('mgmt.recovered') : '');

        return new Envelope(
            from: $address !== '' ? new Address($address, $name) : null,
            subject: trim(config('mgmt.mail.subject_prefix', '[GIA RD]').' '.$label.' - '.$alert),
        );
    }

    public function content(): Content
    {
        $device = $this->event->device;

        return new Content(view: 'mgmt.mail.alert', with: [
            'event' => $this->event,
            'rule' => $this->rule,
            'recovery' => $this->recovery,
            'deviceLabel' => $device ? CheckDeviceNotifications::deviceLabel($device) : '—',
            'alertLabel' => AlertService::typeLabel($this->event->type),
            'when' => app(AlertService::class)->local($this->recovery ? ($this->event->resolved_at ?? now()) : $this->event->opened_at),
            'link' => $device ? route('devices.show', $device->id).'#manage' : route('mgmt.alerts'),
        ]);
    }
}
