<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Data Privacy Consent (WRD s8 S/N 1, s9): a signed-in user reaches no module until they have
 * accepted the current version of the Data Privacy Notice. Only what the consent screen itself
 * needs stays open: the profile (which says consent is required), the consent call, sign-out
 * and the idle timer's keep-alive.
 */
class EnsurePrivacyConsent
{
    private const OPEN = ['api/auth/me', 'api/auth/privacy-consent', 'api/auth/logout', 'api/session/ping'];

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if ($user && ! $user->hasPrivacyConsent() && ! $request->is(...self::OPEN)) {
            return errorResponse(403, 'Accept the Data Privacy Notice to continue.', ['redirect' => '/auth/privacy-consent'], 403);
        }

        return $next($request);
    }
}
