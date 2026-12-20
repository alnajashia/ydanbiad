<?php

namespace App\Features\Users\Application\UseCases;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Audit\Infrastructure\Persistence\Models\ActivityLog;
use App\Features\Users\Application\DTOs\LoginDTO;
use App\Features\Users\Application\Services\AuthError;
use App\Features\Users\Application\Services\TokenService;
use App\Features\Users\Domain\Entities\UserEntity;
use App\Features\Users\Domain\Repositories\UserRepositoryInterface;
use App\Features\Users\Infrastructure\Persistence\Models\User;

class LoginUserUseCase
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly TokenService $tokens,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @return array{user: UserEntity, access_token: string, refresh_token: string, token_type: string, expires_in: int}
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function execute(LoginDTO $dto): array
    {
        $user = $this->users->findByCredentials($dto->phone, $dto->password);

        if ($user === null) {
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

        $userModel = User::query()->find($user->id);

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
