<?php

// Modified by GIA Consulting: GIA RD remote management, step-up re-confirmation.

namespace App\Services\Mgmt;

use App\Models\User;
use App\Support\TwoFactor;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The console has no step-up mechanism of its own, so dangerous management
 * actions (ad-hoc scripts, uninstall, group-wide deploys) ask again: the
 * account password, plus a current TOTP code when the user has 2FA. A pass
 * is remembered in the session for config('mgmt.step_up_seconds').
 *
 * SSO-only accounts without a local password cannot step up; they must use
 * an account with a password for these actions (documented in the guide).
 */
final class StepUp
{
    private const KEY = 'mgmt_step_up_at';

    public static function fresh(): bool
    {
        $at = (int) session(self::KEY, 0);

        return $at > 0 && time() - $at <= (int) config('mgmt.step_up_seconds', 600);
    }

    public static function needsCode(User $user): bool
    {
        return $user->hasTwoFactorEnabled();
    }

    /** @return string|null null on success, otherwise the error to show */
    public static function confirm(User $user, string $password, string $code = ''): ?string
    {
        $key = 'mgmt-step-up|'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return __('mgmt.step_up_throttled');
        }

        if ($password === '' || ! is_string($user->password) || ! Hash::check($password, $user->password)) {
            RateLimiter::hit($key, 300);

            return __('mgmt.step_up_wrong_password');
        }

        if (self::needsCode($user)) {
            $error = TwoFactor::consumeTotp($user, trim($code));
            if ($error !== null) {
                RateLimiter::hit($key, 300);

                return $error;
            }
        }

        RateLimiter::clear($key);
        session([self::KEY => time()]);

        return null;
    }

    public static function forget(): void
    {
        session()->forget(self::KEY);
    }
}
