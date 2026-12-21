<?php

namespace App\Features\Users\Application\UseCases;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Audit\Infrastructure\Persistence\Models\ActivityLog;
use App\Features\Employees\Application\Support\JobRoleResolver;
use App\Features\Users\Application\DTOs\LoginDTO;
use App\Features\Users\Application\Services\AuthError;
use App\Features\Users\Application\Services\AuthRateLimiter;
use App\Features\Users\Application\Services\TokenService;
use App\Features\Users\Domain\Entities\UserEntity;
use App\Features\Users\Domain\Repositories\UserRepositoryInterface;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Validation\ValidationException;

class LoginUserUseCase
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly TokenService $tokens,
        private readonly ActivityLogger $activity,
        private readonly AuthRateLimiter $rateLimiter,
    ) {}

    /**
     * @return array{user: UserEntity, access_token: string, refresh_token: string, token_type: string, expires_in: int}
     *
     * @throws ValidationException
     */
    public function execute(LoginDTO $dto, ?string $ip = null): array
    {
        // Per phone number only: after the fixed number of failed
        // attempts this phone waits a fixed duration (told exactly
        // in the 429); everyone else — including the same shared
        // network — keeps logging in normally.
        $blocked = $this->rateLimiter->blocked(
            'login', $dto->phone->value, AuthRateLimiter::LOGIN_MAX_FAILURES, 'تسجيل الدخول', $ip,
        );
        if ($blocked !== null) {
            $exception = ValidationException::withMessages([
                'phone' => [$blocked->getData(true)['message']],
            ]);
            $exception->response = $blocked;
            throw $exception;
        }

        $user = $this->users->findByCredentials($dto->phone, $dto->password);

        if ($user === null) {
            $this->rateLimiter->recordFailure(
                'login', $dto->phone->value, AuthRateLimiter::LOGIN_WINDOW_SECONDS, $ip,
            );
            $this->logFailedAttempt($dto->phone->value, 'invalid_credentials');

            AuthError::throwKnown('phone', 'invalid_credentials', 'auth.invalid_credentials');
        }

        if (! $user->canAuthenticate()) {
            $this->logFailedAttempt($dto->phone->value, 'account_not_active');

            // Credentials were correct, so it is safe to say WHY the
            // account cannot log in: suspended vs awaiting activation.
            AuthError::throwKnown(
                'phone',
                $user->isSuspended() ? 'account_suspended' : 'account_pending_activation',
                $user->isSuspended() ? 'auth.account_suspended' : 'auth.account_pending_activation',
            );
        }

        // Every system employee except the admin must belong to a
        // branch to log in. Credentials were correct, so say exactly
        // why and what to do — and issue no token. Like the suspended
        // case above this is not counted as a rate-limit failure.
        $userModel = User::query()->find($user->id);

        if ($userModel !== null && JobRoleResolver::staffWithoutBranch($userModel)) {
            $this->logFailedAttempt($dto->phone->value, 'staff_without_branch');

            AuthError::throwKnown('phone', 'staff_without_branch', 'auth.staff_without_branch');
        }

        // Correct credentials clear this phone's failure bucket.
        // (Suspended / pending accounts above are NOT counted: their
        // password was right, so they keep getting the explicit
        // suspended/pending message instead of a wait.)
        $this->rateLimiter->clear('login', $dto->phone->value);

        $this->activity->log($userModel, 'auth.login', $userModel, [], [
            'phone' => $dto->phone->value,
        ]);

        return ['user' => $user, ...$this->tokens->issuePair($user)];
    }

    /**
     * Every failed login is logged (phone only — never the password). Five
     * failures for the same phone within an hour also raise a
     * security.suspicious event.
     */
    private function logFailedAttempt(string $phone, string $reason): void
    {
        $this->activity->log(null, 'auth.login_failed', null, [], [
            'phone' => $phone,
            'reason' => $reason,
        ]);

        $recentFailures = ActivityLog::query()
            ->where('action', 'auth.login_failed')
            ->where('created_at', '>=', now()->subHour())
            ->where('new_values->phone', $phone)
            ->count();

        if ($recentFailures >= 5) {
            $this->activity->log(null, 'security.suspicious', null, [], [
                'phone' => $phone,
                'failed_attempts' => $recentFailures,
                'reason' => 'repeated_failed_logins',
            ]);
        }
    }
}
