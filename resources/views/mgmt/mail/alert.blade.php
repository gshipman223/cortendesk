{{-- Modified by GIA Consulting: GIA RD remote management alert email. --}}
@component('mail.layout', ['title' => $alertLabel])
    <p style="margin:0 0 12px;font-size:17px;font-weight:600;">
        @if ($recovery)
            {{ __('mgmt.mail_recovered', ['alert' => $alertLabel]) }}
        @else
            {{ $alertLabel }}
        @endif
    </p>
    <table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;font-size:14px;margin:0 0 16px;">
        <tr><td style="padding:4px 12px 4px 0;color:#7b8794;width:110px;">{{ __('mgmt.mail_device') }}</td><td style="padding:4px 0;font-weight:600;">{{ $deviceLabel }}</td></tr>
        <tr><td style="padding:4px 12px 4px 0;color:#7b8794;">{{ __('mgmt.mail_alert') }}</td><td style="padding:4px 0;">{{ $alertLabel }} — {{ $rule->name }}</td></tr>
        @if ($event->value)
            <tr><td style="padding:4px 12px 4px 0;color:#7b8794;">{{ __('mgmt.mail_value') }}</td><td style="padding:4px 0;">{{ $event->value }}</td></tr>
        @endif
        <tr><td style="padding:4px 12px 4px 0;color:#7b8794;">{{ __('mgmt.mail_time') }}</td><td style="padding:4px 0;">{{ $when }}</td></tr>
    </table>
    <p style="margin:0 0 16px;">{{ $event->message }}</p>
    <p style="margin:0;">
        <a href="{{ $link }}" style="display:inline-block;background:#e2652e;color:#ffffff;text-decoration:none;padding:10px 16px;border-radius:6px;font-weight:600;">{{ __('mgmt.mail_open_device') }}</a>
    </p>
@endcomponent
