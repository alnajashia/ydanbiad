<?php

namespace App\Http\Middleware;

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
}
