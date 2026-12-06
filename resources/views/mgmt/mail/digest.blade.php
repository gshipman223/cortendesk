{{-- Modified by GIA Consulting: GIA RD remote management alert digest. --}}
@component('mail.layout', ['title' => $rule->name])
    <p style="margin:0 0 12px;font-size:17px;font-weight:600;">{{ __('mgmt.digest_heading', ['rule' => $rule->name]) }}</p>
    <table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;font-size:13px;border-collapse:collapse;">
        @foreach ($events as $e)
            <tr style="border-top:1px solid #e3e6ea;">
                <td style="padding:6px 8px 6px 0;white-space:nowrap;color:#7b8794;">{{ $svc->local($e->opened_at) }}</td>
                <td style="padding:6px 8px 6px 0;">
                    @if ($e->device)
                        <a href="{{ route('devices.show', $e->device->id) }}#manage">{{ \App\Console\Commands\CheckDeviceNotifications::deviceLabel($e->device) }}</a>
                    @endif
                </td>
                <td style="padding:6px 0;">{{ $e->message }} @if ($e->state === 'resolved' && ! in_array($e->type, \App\Services\Mgmt\AlertService::ONE_SHOT, true)) ({{ __('mgmt.recovered') }}) @endif</td>
            </tr>
        @endforeach
    </table>
@endcomponent
