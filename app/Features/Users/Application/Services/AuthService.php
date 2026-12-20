<?php

namespace App\Features\Users\Application\Services;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Users\Application\DTOs\LoginDTO;
use App\Features\Users\Application\DTOs\RegisterUserDTO;
use App\Features\Users\Application\UseCases\LoginUserUseCase;
use App\Features\Users\Application\UseCases\LogoutUserUseCase;
use App\Features\Users\Application\UseCases\RefreshTokenUseCase;
use App\Features\Users\Application\UseCases\RegisterUserUseCase;
use App\Features\Users\Domain\Entities\UserEntity;
use App\Features\Users\Infrastructure\Persistence\Models\User;

class AuthService
{
    public function __construct(
        private readonly RegisterUserUseCase $registerUser,
        private readonly LoginUserUseCase $loginUser,
        private readonly LogoutUserUseCase $logoutUser,
        private readonly RefreshTokenUseCase $refreshToken,
        private readonly TokenService $tokens,
        private readonly ActivityLogger $activity,
    ) {}

    public function register(RegisterUserDTO $dto): UserEntity
    {
        return $this->registerUser->execute($dto);
    }

    /**
     * @return array{user: UserEntity, access_token: string, refresh_token: string, token_type: string, expires_in: int}
     */
    public function login(LoginDTO $dto, ?string $ip = null): array
    {
        return $this->loginUser->execute($dto, $ip);
    }

    public function logout(?int $accessTokenId, ?User $actor = null): void
    {
        $this->logoutUser->execute($accessTokenId, $actor);
    }

    /**
     * @return array{user: UserEntity, access_token: string, refresh_token: string, token_type: string, expires_in: int}
     */
    public function refresh(string $plainToken): array
    {
        return $this->refreshToken->execute($plainToken);
    }

    /**
     * Log the user out of every device: all access and refresh tokens.
     */
    public function logoutEverywhere(int $userId): void
    {
        $this->tokens->revokeAllSessions($userId);

        $user = User::query()->find($userId);

        $this->activity->log($user, 'auth.logout_all', $user);
    }
}
