<?php

namespace App\Features\Users\Presentation\Http\Controllers;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Users\Application\DTOs\CreateUserDTO;
use App\Features\Users\Application\DTOs\UpdateUserDTO;
use App\Features\Users\Application\Services\UserService;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use App\Features\Users\Presentation\Http\Controllers\Concerns\GuardsStaffPersonalData;
use App\Features\Users\Presentation\Http\Requests\StoreUserRequest;
use App\Features\Users\Presentation\Http\Requests\UpdateUserRequest;
use App\Features\Users\Presentation\Http\Resources\UserResource;
use App\Http\Controllers\Controller;
use App\Http\Support\PaginatorAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class UserController extends Controller
{
    use GuardsStaffPersonalData;

    public function __construct(
        private readonly UserService $userService,
        private readonly ActivityLogger $activity,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(max($request->integer('per_page', 15), 1), 100);

        return UserResource::collection(PaginatorAdapter::toLengthAwarePaginator($this->userService->paginate($perPage), $request));
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $user = $this->userService->create(CreateUserDTO::toDto($validated));

        return response()->json(['user' => new UserResource($user)], 201);
    }

    public function show(User $user): JsonResponse
    {
        $entity = $this->userService->find($user->id);

        if ($entity === null) {
            abort(404);
        }

        return response()->json(['user' => new UserResource($entity)]);
    }

    public function update(UpdateUserRequest $request, int $userId): JsonResponse
    {
        $this->guardStaffPersonalEdit($request, $userId);
        $validated = $request->validated();

        $updated = $this->userService->update($userId, UpdateUserDTO::toDto($validated));

        return response()->json(['user' => new UserResource($updated)]);
    }

    public function destroy(int $userId): JsonResponse
    {
        $this->userService->delete($userId);

        return response()->json(['message' => 'User deleted.']);
    }

    public function activate(Request $request, int $userId): JsonResponse
    {
        $before = User::query()->find($userId);

        $activated = $this->userService->activate($userId);

        $this->activity->log($request->user(), 'admin.user_activated', $before, [
            'status' => $before?->status?->value,
        ], [
            'status' => 'active',
        ]);

        return response()->json(['user' => new UserResource($activated)]);
    }

    public function suspend(Request $request, int $userId): JsonResponse
    {
        $before = User::query()->find($userId);

        $suspended = $this->userService->suspend($userId);

        $this->activity->log($request->user(), 'admin.user_suspended', $before, [
            'status' => $before?->status?->value,
        ], [
            'status' => 'suspended',
        ]);

        return response()->json(['user' => new UserResource($suspended)]);
    }
}
