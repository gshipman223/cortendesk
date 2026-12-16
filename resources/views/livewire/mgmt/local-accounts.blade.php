{{-- Modified by GIA Consulting: Local Accounts panel. Passwords are posted only on submit and cleared before render. --}}
@php
    $fmt = function (?string $iso) {
        if ($iso === null || $iso === '') {
            return '—';
        }
        try {
            return \Illuminate\Support\Carbon::parse($iso)->timezone(config('app.timezone'))->format('Y-m-d H:i');
        } catch (\Throwable) {
            return '—';
        }
    };
    $sourceLabel = fn (string $s) => \App\Livewire\Mgmt\LocalAccounts::sourceLabel($s);
    $onlyAdmin = count($lastAdmins) <= 1 ? ($lastAdmins[0] ?? null) : null;
@endphp
<div class="gia-la" @if ($pending && $dialog === null) wire:poll.3s.visible @endif>
    <style>
        .gia-la .gia-la-mark { color: #6CD9C8; }
        html[data-bs-theme="light"] .gia-la .gia-la-mark { color: #37685F; }
        .gia-la .gia-la-head { background: #0A0A0A; color: #F5F5F0; border-radius: var(--rd-radius, 12px); }
        html[data-bs-theme="light"] .gia-la .gia-la-head { background: #F5F5F0; color: #0A0A0A; border: 1px solid var(--rd-border, rgba(0,0,0,.08)); }
    </style>

    <div class="gia-la-head d-flex flex-wrap gap-2 align-items-center justify-content-between px-3 py-2 mb-3">
        <div>
            <div class="fw-semibold"><i class="ri-group-line gia-la-mark me-1"></i>{{ __('mgmt.la_title') }}</div>
            <div class="fs-12 opacity-75">
                @if ($fetchedAt)
                    {{ __('mgmt.la_fetched', ['when' => $fetchedAt->diffForHumans()]) }}
                @else
                    {{ __('mgmt.la_never') }}
                @endif
            </div>
        </div>
        <button type="button" class="btn btn-sm btn-primary" wire:click="refreshAccounts" @disabled($pending)>
            <i class="ri-refresh-line me-1"></i>{{ __('mgmt.la_refresh') }}
        </button>
    </div>

    @if ($note !== '')
        <div class="fs-13 mb-2 {{ $noteOk ? 'text-success' : 'text-danger' }}" role="status">
            <i class="{{ $noteOk ? 'ri-check-line' : 'ri-error-warning-line' }} me-1"></i>{{ $note }}
        </div>
    @endif
    @if ($status)
        <div class="alert {{ $pending ? 'alert-info' : (($job && $job->isSuccess()) ? 'alert-success' : 'alert-danger') }} py-2 fs-13" role="status">
            @if ($pending)<span class="spinner-border spinner-border-sm me-1" role="status"></span>@endif
            {{ $status }}
        </div>
    @endif
    @if ($listError)
        <div class="alert alert-warning py-2 fs-13">{{ $listError }}</div>
    @endif

    <p class="fs-12 text-muted">{{ __('mgmt.la_intro') }}</p>

    <div class="card"><div class="table-responsive">
        <table class="table table-sm table-hover mb-0 fs-13 align-middle">
            <thead>
                <tr>
                    <th>{{ __('mgmt.la_col_name') }}</th>
                    <th>{{ __('mgmt.la_col_full') }}</th>
                    <th>{{ __('mgmt.la_col_enabled') }}</th>
                    <th>{{ __('mgmt.la_col_admin') }}</th>
                    <th>{{ __('mgmt.la_col_required') }}</th>
                    <th>{{ __('mgmt.la_col_last_set') }}</th>
                    <th>{{ __('mgmt.la_col_expires') }}</th>
                    <th>{{ __('mgmt.la_col_logon') }}</th>
                    <th>{{ __('mgmt.la_col_locked') }}</th>
                    <th>{{ __('mgmt.la_col_source') }}</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            @forelse ($rows as $row)
                @php
                    $local = ($row['source'] ?? '') === 'Local';
                    $last = $onlyAdmin !== null && $onlyAdmin === ($row['name'] ?? '');
                    $acct = $row['name'] ?? '';
                @endphp
                <tr wire:key="la-{{ $row['name'] }}">
                    <td class="fw-semibold">{{ $row['name'] }}</td>
                    <td>{{ $row['full_name'] !== '' ? $row['full_name'] : '—' }}</td>
                    <td>{{ ! empty($row['enabled']) ? __('mgmt.yes') : __('mgmt.no') }}</td>
                    <td>{{ ! empty($row['is_admin']) ? __('mgmt.yes') : __('mgmt.no') }}</td>
                    <td>{{ ! empty($row['password_required']) ? __('mgmt.yes') : __('mgmt.no') }}</td>
                    <td class="text-nowrap">{{ $fmt($row['password_last_set'] ?? null) }}</td>
                    <td class="text-nowrap">{{ ! empty($row['password_never_expires']) ? __('mgmt.la_never_expires') : $fmt($row['password_expires'] ?? null) }}</td>
                    <td class="text-nowrap">{{ $fmt($row['last_logon'] ?? null) }}</td>
                    <td>{{ ! empty($row['locked_out']) ? __('mgmt.yes') : __('mgmt.no') }}</td>
                    <td><span class="badge bg-secondary-subtle text-secondary">{{ $sourceLabel((string) ($row['source'] ?? 'Unknown')) }}</span></td>
                    <td class="text-end text-nowrap">
                        <div class="dropdown">
                            <button type="button" class="btn btn-sm btn-outline-light" data-bs-toggle="dropdown" aria-expanded="false" @disabled($pending)>{{ __('mgmt.la_actions') }}</button>
                            <ul class="dropdown-menu dropdown-menu-end">
                                <li><button type="button" class="dropdown-item" @disabled(! $local) wire:click="open('reset_password', '{{ $acct }}')">{{ __('mgmt.la_reset') }}</button></li>
                                <li><button type="button" class="dropdown-item" @disabled(! $local) wire:click="open('remove_password', '{{ $acct }}')">{{ __('mgmt.la_remove') }}</button></li>
                                <li><button type="button" class="dropdown-item" @disabled(! $local) wire:click="open('password_never_expires', '{{ $acct }}')">{{ ! empty($row['password_never_expires']) ? __('mgmt.la_allow_expire') : __('mgmt.la_set_never') }}</button></li>
                                <li><hr class="dropdown-divider"></li>
                                @if (! empty($row['enabled']))
                                    <li><button type="button" class="dropdown-item" @disabled($last) wire:click="open('disable', '{{ $acct }}')">{{ __('mgmt.la_disable') }}</button></li>
                                @else
                                    <li><button type="button" class="dropdown-item" wire:click="open('enable', '{{ $acct }}')">{{ __('mgmt.la_enable') }}</button></li>
                                @endif
                                <li><button type="button" class="dropdown-item" @disabled(empty($row['locked_out'])) wire:click="open('unlock', '{{ $acct }}')">{{ __('mgmt.la_unlock') }}</button></li>
                            </ul>
                        </div>
                        @unless ($local)
                            <div class="fs-11 text-muted mt-1">{{ __('mgmt.la_microsoft_online') }}</div>
                        @endunless
                        @if ($last)
                            <div class="fs-11 text-warning mt-1">{{ __('mgmt.la_last_admin') }}</div>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="11" class="text-muted">{{ __('mgmt.la_empty') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div></div>

    @if ($dialog !== null)
        <div class="modal fade show d-block" tabindex="-1" role="dialog" aria-modal="true" style="background: rgba(10,10,10,.6);" wire:keydown.escape="close">
            <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
                <form wire:submit="submit">
                    <div class="modal-header">
                        <h5 class="modal-title">{{ \App\Livewire\Mgmt\LocalAccounts::kindLabel((string) $dialog) }} — {{ $account }}</h5>
                        <button type="button" class="btn-close" wire:click="close" aria-label="{{ __('mgmt.cancel') }}"></button>
                    </div>
                    <div class="modal-body">
                        <p class="fs-13">{{ \App\Livewire\Mgmt\LocalAccounts::confirmText((string) $dialog, $account) }}</p>
                        @if ($onlyAdmin === $account && $dialog !== 'disable')
                            <div class="alert alert-warning py-2 fs-13">{{ __('mgmt.la_last_admin_warn') }}</div>
                        @endif
                        @if ($dialog === 'reset_password')
                            <div x-data="{ reveal: false }">
                            <label class="form-label" for="gia-la-pw">{{ __('mgmt.la_new_password') }}</label>
                            <div class="input-group mb-2">
                                <input id="gia-la-pw" class="form-control" :type="reveal ? 'text' : 'password'" wire:model="password" autocomplete="new-password" maxlength="256">
                                <button type="button" class="btn btn-outline-light" @click="reveal = !reveal" x-text="reveal ? '{{ __('mgmt.la_hide') }}' : '{{ __('mgmt.la_show') }}'">{{ __('mgmt.la_show') }}</button>
                            </div>
                            <label class="form-label" for="gia-la-pw2">{{ __('mgmt.la_confirm_password') }}</label>
                            <input id="gia-la-pw2" class="form-control mb-2" :type="reveal ? 'text' : 'password'" wire:model="passwordConfirm" autocomplete="new-password" maxlength="256">
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="gia-la-change" wire:model="mustChange">
                                <label class="form-check-label" for="gia-la-change">{{ __('mgmt.la_must_change') }}</label>
                            </div>
                        @endif
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light btn-sm" wire:click="close">{{ __('mgmt.cancel') }}</button>
                        <button type="submit" class="btn btn-sm {{ $dialog === 'disable' || $dialog === 'remove_password' ? 'btn-danger' : 'btn-primary' }}">{{ __('mgmt.confirm') }}</button>
                    </div>
                </form>
            </div></div>
        </div>
    @endif
</div>
