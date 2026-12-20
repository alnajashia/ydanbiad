<?php

namespace App\Features\SmsGateway\Presentation\Http\Middleware;

use App\Features\SmsGateway\Infrastructure\Persistence\Models\SmsGatewaySetting;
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
                'message' => 'SMS Gateway key is not configured on the server (set SMS_GATEWAY_KEY).',
            ], 503);
        }

        $provided = (string) ($request->header('X-SMS-GATEWAY-KEY') ?? $request->bearerToken() ?? '');

        if ($provided === '' || ! hash_equals($expected, $provided)) {
            return response()->json([
                'message' => 'Invalid SMS Gateway key.',
            ], 401);
        }

        // Total stop ordered by the system admin: the app cannot connect,
        // fetch messages, report results, or even refresh its heartbeat,
        // exactly as if it did not exist, until the admin allows it again.
        if (SmsGatewaySetting::current()->connection_blocked) {
            return response()->json([
                'message' => 'أوقف مدير النظام الاتصال بهذا التطبيق.',
                'code' => 'sms_connection_blocked',
            ], 403);
        }

        return $next($request);
    }
}
