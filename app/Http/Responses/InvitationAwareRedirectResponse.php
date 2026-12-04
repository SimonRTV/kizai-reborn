<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Contracts\RegisterResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Contracts\VerifyEmailResponse;
use Laravel\Fortify\Fortify;

/**
 * Send users back to a pending station invitation after login (password or two-factor challenge), registration or e-mail verification.
 *
 * Without a pending invitation the Fortify defaults are kept (intended URL, `?verified=1` after verification).
 */
class InvitationAwareRedirectResponse implements LoginResponse, RegisterResponse, TwoFactorLoginResponse, VerifyEmailResponse
{
    /**
     * @param  Request  $request
     */
    public function toResponse($request): JsonResponse|RedirectResponse
    {
        $isVerification = $request->routeIs('verification.verify');
        $isRegistration = $request->routeIs('register.store');
        $isTwoFactorChallenge = $request->routeIs('two-factor.login.store');

        if ($request->wantsJson()) {
            return match (true) {
                $isVerification, $isTwoFactorChallenge => new JsonResponse('', 204),
                $isRegistration => new JsonResponse('', 201),
                default => response()->json(['two_factor' => false]),
            };
        }

        $pendingInvitationUrl = $request->session()->get('pending_invitation_url');

        if (is_string($pendingInvitationUrl) && $request->user()?->hasVerifiedEmail()) {
            $request->session()->forget('pending_invitation_url');

            return redirect()->to($pendingInvitationUrl);
        }

        if (is_string($pendingInvitationUrl)) {
            return to_route('verification.notice');
        }

        return redirect()->intended(match (true) {
            $isVerification => Fortify::redirects('email-verification').'?verified=1',
            $isRegistration => Fortify::redirects('register'),
            default => Fortify::redirects('login'),
        });
    }
}
