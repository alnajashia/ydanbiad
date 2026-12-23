<?php

namespace App\Http\Middleware;

use App\Features\Customers\Infrastructure\Persistence\Models\Customer;
use App\Features\Employees\Application\Support\JobRoleResolver;
use App\Features\Users\Domain\Enums\UserStatus;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountActive
{
    /**
     * Handle an incoming request.
     *
     * Suspended or inactive accounts cannot use protected routes, even
     * with a still-valid access token — the check runs on every
     * authenticated request, so suspending a user mid-session rejects
     * his very next call. The machine-readable `code` lets frontends
     * log him out to the login screen with the Arabic message.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // A customer awaiting the system admin's approval may edit
        // his OWN data (Ahmed, 2026-12-23) and nothing else: his
        // profile, his saved address, his password/phone checks and
        // reading himself. Shipments and every other route stay
        // blocked until approval, exactly as before.
        if ($user !== null && $user->isPendingCustomerApproval()) {
            if ($this->isPendingCustomerSelfService($request)) {
                return $next($request);
            }

            return response()->json([
                'message' => __('auth.account_pending_activation_limited'),
                'code' => 'account_pending_activation',
            ], 403);
        }

        if ($user === null || $user->status !== UserStatus::Active) {
            $suspended = $user !== null && $user->status === UserStatus::Suspended;

            return response()->json([
                'message' => __($suspended ? 'auth.account_suspended' : 'auth.account_not_active'),
                'code' => $suspended ? 'account_suspended' : 'account_not_active',
            ], 403);
        }

        // Every system employee except the admin must belong to a
        // branch. Enforced per request too, so a token issued before
        // the branch was cleared (or before this rule) stops working
        // on the very next call, with the same plain reason login
        // gives. Customers and the admin are unaffected. Logout
        // routes sit outside this middleware, so he can still sign out.
        if (JobRoleResolver::staffWithoutBranch($user)) {
            return response()->json([
                'message' => __('auth.staff_without_branch'),
                'code' => 'staff_without_branch',
            ], 403);
        }

        return $next($request);
    }

    private function isPendingCustomerSelfService(Request $request): bool
    {
        $method = $request->method();
        $path = trim($request->path(), '/');

        $allowed = [
            'GET api/me',
            'GET api/user',
            'POST api/me/password',
            'GET api/customer/profile',
            'PUT api/customer/profile',
            'PATCH api/customer/profile',
            'POST api/customer/phone/send-otp',
            'POST api/customer/phone/verify-otp',
            'GET api/customer/addresses',
            'POST api/customer/addresses',
        ];

        if (in_array("{$method} {$path}", $allowed, true)) {
            return true;
        }

        // His one saved address, by id (ownership re-checked in the
        // controller/service against his own user id).
        if (in_array($method, ['PUT', 'PATCH', 'DELETE'], true)
            && preg_match('#^api/customer/addresses/\d+$#', $path) === 1) {
            return true;
        }

        // His own customer record only — never another customer's.
        if (in_array($method, ['PUT', 'PATCH'], true)
            && preg_match('#^api/customers/(\d+)$#', $path, $matches) === 1) {
            return Customer::query()
                ->whereKey((int) $matches[1])
                ->where('user_id', $request->user()?->id)
                ->exists();
        }

        return false;
    }
}
