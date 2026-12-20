<?php

namespace App\Features\Users\Domain\Entities;

use DateTimeImmutable;

final readonly class RefreshTokenEntity
{
    public function __construct(
        public ?int $id,
        public int $userId,
        public string $tokenHash,
        public ?int $accessTokenId,
        public DateTimeImmutable $expiresAt,
        public ?DateTimeImmutable $revokedAt = null,
        public ?DateTimeImmutable $createdAt = null,
    ) {}

    public function isExpired(): bool
    {
        return $this->expiresAt <= new DateTimeImmutable;
    }

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    public function isValid(): bool
    {
        return ! $this->isExpired() && ! $this->isRevoked();
    }
}
