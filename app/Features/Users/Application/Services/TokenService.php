<?php

namespace App\Features\Users\Application\Services;

use App\Features\Employees\Application\Support\JobRoleResolver;
use App\Features\Users\Domain\Entities\UserEntity;
use App\Features\Users\Domain\Repositories\RefreshTokenRepositoryInterface;
use App\Features\Users\Domain\Repositories\UserRepositoryInterface;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TokenService
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly RefreshTokenRepositoryInterface $refreshTokens,
    ) {}

    /**
     * @return array{access_token: string, refresh_token: string, token_type: string, expires_in: int}
     */
    public function issuePair(UserEntity $user): array
    {
        $access = $this->users->issueAccessToken($user);
        $plainRefreshToken = Str::random(64);

        $this->refreshTokens->create([
            'user_id' => $user->id,
            'token' => hash('sha256', $plainRefreshToken),
            'access_token_id' => $access['id'],
            'expires_at' => now()->addDays(30),
        ]);

        return [
            'access_token' => $access['token'],
            'refresh_token' => $plainRefreshToken,
            'token_type' => 'Bearer',
            'expires_in' => (int) config('sanctum.expiration', 60) * 60,
        ];
    }

    /**
     * Rotate a refresh token atomically inside a transaction with row locking
     * so concurrent mobile requests cannot double-rotate the same token.
     *
     * @return array{user: UserEntity, access_token: string, refresh_token: string, token_type: string, expires_in: int}|null
     */
    public function refresh(string $plainToken): ?array
    {
        $tokenHash = hash('sha256', $plainToken);

        return DB::transaction(function () use ($tokenHash): ?array {
            // Lock the refresh_tokens row to prevent concurrent rotation races.
            DB::table('refresh_tokens')
                ->where('token', $tokenHash)
                ->lockForUpdate()
                ->first();

            $stored = $this->refreshTokens->findByHash($tokenHash);

            if ($stored === null || ! $stored->isValid()) {
                return null;
            }

            $user = $this->users->findById($stored->userId);

            if ($user === null || ! $user->canAuthenticate()) {
                return null;
            }

            // A staff account (everyone except admin/customers) with
            // no branch assigned cannot renew its session either —
            // same rule as login; the next login explains why.
            $userModel = User::query()->find($user->id);

            if ($userModel !== null && JobRoleResolver::staffWithoutBranch($userModel)) {
                return null;
            }

            $this->refreshTokens->revoke($stored);

            if ($stored->accessTokenId !== null) {
                $this->users->revokeAccessTokenById($stored->accessTokenId);
            }

            return ['user' => $user, ...$this->issuePair($user)];
        });
    }

    public function revokeCurrentSession(?int $accessTokenId): void
    {
        if ($accessTokenId === null) {
            return;
        }

        $this->refreshTokens->revokeForAccessToken($accessTokenId);
        $this->users->revokeAccessTokenById($accessTokenId);
    }

    public function revokeAllSessions(int $userId): void
    {
        $this->refreshTokens->revokeAllForUser($userId);
        $this->users->revokeAllAccessTokens($userId);
    }
}
