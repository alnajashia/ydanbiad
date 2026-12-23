<?php

namespace App\Features\Users\Infrastructure\Persistence\Repositories;

use App\Features\Users\Domain\Entities\UserEntity;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Domain\Repositories\UserRepositoryInterface;
use App\Features\Users\Domain\ValueObjects\PhoneNumber;
use App\Features\Users\Infrastructure\Persistence\Mappers\UserMapper;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use App\Shared\Domain\Pagination\PaginatedResult;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\PersonalAccessToken;

class EloquentUserRepository implements UserRepositoryInterface
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): UserEntity
    {
        $model = User::create($data);

        return UserMapper::toEntity($model);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $userId, array $data): UserEntity
    {
        $model = User::findOrFail($userId);
        $oldFrontImage = $model->identity_front_image;
        $oldBackImage = $model->identity_back_image;

        $model->update($data);
        $model->refresh();

        $this->deleteReplacedImages($oldFrontImage, $oldBackImage, $model);

        return UserMapper::toEntity($model);

    }

    public function delete(int $userId): bool
    {
        $model = User::query()->find($userId);

        if ($model === null) {
            return false;
        }

        $this->revokeAllAccessTokens($userId);
        Storage::disk(config('filesystems.uploads_disk', 'public'))->delete(array_filter([
            $model->identity_front_image,
            $model->identity_back_image,
        ]));

        return (bool) $model->delete();
    }

    public function findById(int $id): ?UserEntity
    {
        $model = User::query()->with('customer')->find($id);

        if ($model === null) {
            return null;
        }

        return UserMapper::toEntity($model);

    }

    public function findByPhone(PhoneNumber $phone): ?UserEntity
    {
        $model = User::query()->with('customer')->where('phone', $phone->value)->first();

        if ($model === null) {
            return null;
        }

        return UserMapper::toEntity($model);
    }

    public function findByCredentials(PhoneNumber $phone, string $password): ?UserEntity
    {
        $model = User::query()->with('customer')->where('phone', $phone->value)->first();

        if ($model === null || ! Hash::check($password, $model->password)) {
            return null;
        }

        return UserMapper::toEntity($model);
    }

    /**
     * Delete the old identity images when they were replaced by new ones.
     */
    private function deleteReplacedImages(?string $oldFrontImage, ?string $oldBackImage, User $model): void
    {
        foreach (['identity_front_image' => $oldFrontImage, 'identity_back_image' => $oldBackImage] as $field => $oldImage) {
            if ($oldImage !== null && $oldImage !== $model->{$field}) {
                Storage::disk(config('filesystems.uploads_disk', 'public'))->delete($oldImage);
            }
        }
    }

    /**
     * @return PaginatedResult<int, UserEntity>
     */
    public function paginate(int $perPage = 15, ?UserRole $role = null, ?string $status = null, ?string $search = null): PaginatedResult
    {
        $query = User::query()->with('customer')->latest();

        if ($role !== null) {
            $query->where('role', $role->value);
        }

        if ($status !== null && $status !== '') {
            $query->where('status', $status);
        }

        if ($search !== null && $search !== '') {
            $query->where(function ($q) use ($search): void {
                $q->where('full_name', 'like', '%'.$search.'%')
                    ->orWhere('phone', 'like', '%'.$search.'%');
            });
        }

        $paginator = $query->paginate($perPage);

        $paginator->setCollection(
            $paginator->getCollection()->map(fn (User $model): UserEntity => UserMapper::toEntity($model)),
        );

        return new PaginatedResult(
            items: $paginator->items(),
            total: $paginator->total(),
            perPage: $paginator->perPage(),
            currentPage: $paginator->currentPage(),
        );
    }

    /**
     * @return array{token: string, id: int}
     */
    public function issueAccessToken(UserEntity $user): array
    {
        $model = User::query()->findOrFail($user->id);
        $token = $model->createToken('api');

        return [
            'token' => $token->plainTextToken,
            'id' => (int) $token->accessToken->id,
        ];
    }

    public function revokeAccessTokenById(int $id): void
    {
        PersonalAccessToken::query()->where('id', $id)->delete();
    }

    public function revokeAllAccessTokens(int $userId): void
    {
        PersonalAccessToken::query()
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $userId)
            ->delete();
    }
}
