<?php

namespace App\Features\Users\Infrastructure\Persistence\Mappers;

use App\Features\Users\Domain\Entities\RefreshTokenEntity;
use App\Features\Users\Infrastructure\Persistence\Models\RefreshToken;

/**
 * Maps the Eloquent RefreshToken model to its Domain entity (BE-001:
 * the entity itself no longer imports the Eloquent model).
 */
final class RefreshTokenMapper
{
    public static function toEntity(RefreshToken $token): RefreshTokenEntity
    {
        return new RefreshTokenEntity(
            id: $token->id,
            userId: $token->user_id,
            tokenHash: $token->token,
            accessTokenId: $token->access_token_id,
            expiresAt: $token->expires_at->toDateTimeImmutable(),
            revokedAt: $token->revoked_at?->toDateTimeImmutable(),
            createdAt: $token->created_at?->toDateTimeImmutable(),
        );
    }
}
