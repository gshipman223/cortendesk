{{-- Modified by GIA Consulting: step-up re-confirmation (password, plus 2FA code when enrolled). --}}
@if ($stepUpOpen)
    <div class="modal fade show d-block" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="mgmt-stepup-title" style="background: rgba(0,0,0,.6);" wire:keydown.escape="cancelStepUp">
        <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
            <form wire:submit="confirmStepUp">
                <div class="modal-header"><h5 id="mgmt-stepup-title" class="modal-title"><i class="ri-shield-keyhole-line me-1"></i>{{ __('mgmt.step_up_title') }}</h5>
                    <button type="button" class="btn-close" aria-label="{{ __('mgmt.close') }}" wire:click="cancelStepUp"></button></div>
                <div class="modal-body">
                    <p class="fs-13">{{ __('mgmt.step_up_explain') }}</p>
                    <label class="form-label" for="mgmt-stepup-pw">{{ __('mgmt.password') }}</label>
                    <input id="mgmt-stepup-pw" type="password" class="form-control mb-2" autocomplete="current-password" wire:model="stepUpPassword" required>
                    @if (auth()->user()?->hasTwoFactorEnabled())
                        <label class="form-label" for="mgmt-stepup-code">{{ __('mgmt.two_factor_code') }}</label>
                        <input id="mgmt-stepup-code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" class="form-control" wire:model="stepUpCode" required>
                    @endif
                    @if ($stepUpError !== '')<div class="text-danger fs-13 mt-2">{{ $stepUpError }}</div>@endif
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" wire:click="cancelStepUp">{{ __('mgmt.cancel') }}</button><button class="btn btn-danger">{{ __('mgmt.confirm') }}</button></div>
            </form>
        </div></div>
    </div>
@endif
