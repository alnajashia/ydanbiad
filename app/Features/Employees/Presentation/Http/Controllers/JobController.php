<?php

namespace App\Features\Employees\Presentation\Http\Controllers;

use App\Features\Employees\Application\DTOs\CreateJobDTO;
use App\Features\Employees\Application\DTOs\UpdateJobDTO;
use App\Features\Employees\Application\Services\JobService;
use App\Features\Employees\Presentation\Http\Requests\StoreJobRequest;
use App\Features\Employees\Presentation\Http\Requests\UpdateJobRequest;
use App\Features\Employees\Presentation\Http\Resources\JobResource;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use App\Http\Controllers\Controller;
use App\Http\Support\PaginatorAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class JobController extends Controller
{
    public function __construct(
        private readonly JobService $jobService,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(max($request->integer('per_page', 15), 1), 100);

        return JobResource::collection(PaginatorAdapter::toLengthAwarePaginator($this->jobService->paginate($perPage), $request));
    }

    public function store(StoreJobRequest $request): JsonResponse
    {
        $job = $this->jobService->create(CreateJobDTO::toDto($request->validated()));

        return response()->json(['job' => new JobResource($job)], 201);
    }

    public function show(int $job): JsonResponse
    {
        $entity = $this->jobService->find($job);

        if ($entity === null) {
            abort(404);
        }

        return response()->json(['job' => new JobResource($entity)]);
    }

    /**
     * Renaming/deleting a job changes the role and job permissions
     * of everyone holding it — never over a protected account by
     * someone other than its owner.
     */
    private function guardProtectedHolder(Request $request, int $job): void
    {
        abort_if(
            User::query()
                ->where('is_protected', true)
                ->where('id', '!=', $request->user()?->id)
                ->whereHas('employee', fn ($query) => $query->where('job_id', $job))
                ->exists(),
            403,
            __('errors.user_protected'),
        );
    }

    public function update(UpdateJobRequest $request, int $job): JsonResponse
    {
        $this->guardProtectedHolder($request, $job);

        $entity = $this->jobService->find($job);

        if ($entity === null) {
            abort(404);
        }

        $updated = $this->jobService->update($job, UpdateJobDTO::toDto($request->validated()));

        return response()->json(['job' => new JobResource($updated)]);
    }

    public function destroy(Request $request, int $job): JsonResponse
    {
        $this->guardProtectedHolder($request, $job);

        $entity = $this->jobService->find($job);

        if ($entity === null) {
            abort(404);
        }

        $this->jobService->delete($job);

        return response()->json(['message' => 'Job deleted.']);
    }
}
