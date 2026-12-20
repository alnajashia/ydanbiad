<?php

namespace App\Features\SmsGateway\Presentation\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates the "يد بيد SMS Sender" Android app via a shared secret
 * (`SMS_GATEWAY_KEY` in .env / CranL Environment Variables).
 */
class VerifySmsGatewayKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('services.sms_gateway.key', '');

        if ($expected === '') {
            return response()->json([
                'message' => 'تعذر التحقق من اتصال التطبيق بالنظام، راجع مدير النظام.',
                'code' => 'gateway_key_not_configured',
            ], 503);
        }

        $provided = (string) ($request->header('X-SMS-GATEWAY-KEY') ?? $request->bearerToken() ?? '');

        if ($provided === '' || ! hash_equals($expected, $provided)) {
            return response()->json([
                'message' => 'تعذر التحقق من اتصال التطبيق بالنظام، راجع مدير النظام.',
                'code' => 'invalid_gateway_key',
            ], 401);
        }

        // NOTE: there is deliberately NO global connection block here.
        // Control is per device account only (each device's own
        // connection_blocked flag, checked in SmsGatewayController
        // after the device is identified). A legacy global flag once
        // blocked every phone — including the login endpoint — even
        // after its admin UI was deleted, so an allowed device could
        // never log in. It must never come back in this middleware.

        return $next($request);
    }
}
