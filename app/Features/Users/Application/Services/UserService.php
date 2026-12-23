<?php

namespace App\Features\Users\Application\Services;

use App\Features\Customers\Infrastructure\Persistence\Models\CustomerNotification;
use App\Features\Customers\Infrastructure\Persistence\Models\SmsMessage;
use App\Features\Users\Application\DTOs\CreateUserDTO;
use App\Features\Users\Application\DTOs\UpdateUserDTO;
use App\Features\Users\Application\UseCases\CreateUserUseCase;
use App\Features\Users\Application\UseCases\DeleteUserUseCase;
use App\Features\Users\Application\UseCases\GetUserUseCase;
use App\Features\Users\Application\UseCases\ListUsersUseCase;
use App\Features\Users\Application\UseCases\UpdateUserUseCase;
use App\Features\Users\Domain\Entities\UserEntity;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Domain\Enums\UserStatus;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use App\Shared\Domain\Pagination\PaginatedResult;
use DateTimeImmutable;

class UserService
{
    public function __construct(
        private readonly ListUsersUseCase $listUsers,
        private readonly GetUserUseCase $getUser,
        private readonly CreateUserUseCase $createUser,
        private readonly UpdateUserUseCase $updateUser,
        private readonly DeleteUserUseCase $deleteUser,
    ) {}

    /**
     * @return PaginatedResult<int, UserEntity>
     */
    public function paginate(int $perPage = 15, ?UserRole $role = null, ?string $status = null, ?string $search = null): PaginatedResult
    {
        return $this->listUsers->execute($perPage, $role, $status, $search);
    }

    public function find(int $id): ?UserEntity
    {
        return $this->getUser->execute($id);
    }

    public function create(CreateUserDTO $dto): UserEntity
    {
        return $this->createUser->execute($dto);
    }

    public function update(int $userId, UpdateUserDTO $dto): UserEntity
    {
        $before = $dto->status === UserStatus::Active ? $this->getUser->execute($userId) : null;
        $updated = $this->updateUser->execute($userId, $dto);
        if ($before !== null && ! $before->isActive()) {
            $this->stampAccountVerified($userId);
            $updated = $this->getUser->execute($userId) ?? $updated;
        }

        // Activating through the edit form notifies exactly like the
        // activate button: only on a real suspended→active change.
        if ($before !== null && ! $before->isActive()) {
            $this->notifyAccountActivated($updated);
        }

        return $updated;
    }

    public function delete(int $userId): bool
    {
        return $this->deleteUser->execute($userId);
    }

    /**
     * Activate a suspended account so it can log in again. The user
     * is told his account was confirmed: an in-app notification plus
     * an SMS outbox row (stored only — sending is a later step).
     * Re-activating an already active account notifies nobody.
     */
    public function activate(int $userId): UserEntity
    {
        $before = $this->getUser->execute($userId);
        $activated = $this->updateUser->execute($userId, new UpdateUserDTO(status: UserStatus::Active));
        if ($before !== null && ! $before->isActive()) {
            $this->stampAccountVerified($userId);
            $activated = $this->getUser->execute($userId) ?? $activated;
        }

        if ($before !== null && ! $before->isActive()) {
            $this->notifyAccountActivated($activated);
        }

        return $activated;
    }

    /**
     * Suspend an account: it can no longer log in or use the API.
     */
    public function suspend(int $userId): UserEntity
    {
        return $this->updateUser->execute($userId, new UpdateUserDTO(status: UserStatus::Suspended));
    }

    /**
     * First approval stamps account_verified_at (never overwrites):
     * it is what separates «awaiting approval» — who may log in only
     * to edit his own data (2026-12-23) — from a customer suspended
     * after approval, who stays fully blocked.
     */
    private function stampAccountVerified(int $userId): void
    {
        User::query()
            ->whereKey($userId)
            ->whereNull('account_verified_at')
            ->update(['account_verified_at' => (new DateTimeImmutable)->format('Y-m-d H:i:s')]);
    }

    /**
     * Tell the user his account was activated: an in-app
     * notification plus an SMS row in sms_messages addressed to his
     * phone (stored queued only — sending is a later step).
     */
    private function notifyAccountActivated(UserEntity $user): void
    {
        $body = 'تم تفعيل حسابك بنجاح في خدمة «يد بيد». شكراً لتسجيلك معنا، يمكنك الآن تسجيل الدخول واستخدام التطبيق.';

        CustomerNotification::create([
            'user_id' => $user->id,
            'shipment_id' => null,
            'title' => 'تم تفعيل حسابك بنجاح',
            'body' => $body,
            'recipient_phone' => $user->phone->value,
        ]);

        SmsMessage::create([
            'recipient_phone' => $user->phone->value,
            'body' => $body,
            'purpose' => 'account_activated',
            'shipment_id' => null,
            'user_id' => $user->id,
            'status' => 'queued',
        ]);
    }
}
