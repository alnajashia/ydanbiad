<?php

namespace App\Features\Employees\Infrastructure\Persistence\Repositories;

use App\Features\Employees\Domain\Entities\EmployeeEntity;
use App\Features\Employees\Domain\Repositories\EmployeeRepositoryInterface;
use App\Features\Employees\Infrastructure\Persistence\Mappers\EmployeeMapper;
use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Locations\Infrastructure\Persistence\Support\BranchManagerSynchronizer;
use App\Shared\Domain\Pagination\PaginatedResult;

class EloquentEmployeeRepository implements EmployeeRepositoryInterface
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): EmployeeEntity
    {
        // A staff account may already own the record born with it
        // (users page) — adopt that record with the branch/job given
        // here instead of colliding with its unique user_id.
        $model = Employee::query()->updateOrCreate(
            ['user_id' => $data['user_id']],
            $data,
        );
        BranchManagerSynchronizer::syncFromEmployee($model);
        $model->load(['job', 'user', 'branch']);

        return EmployeeMapper::toEntity($model);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $employeeId, array $data): EmployeeEntity
    {
        $model = Employee::query()->findOrFail($employeeId);
        $model->update($data);
        $model->refresh();
        BranchManagerSynchronizer::syncFromEmployee($model);
        $model->load(['job', 'user', 'branch']);

        return EmployeeMapper::toEntity($model);
    }

    public function delete(int $employeeId): bool
    {
        $model = Employee::query()->find($employeeId);

        if ($model === null) {
            return false;
        }

        $deleted = (bool) $model->delete();

        if ($deleted) {
            BranchManagerSynchronizer::syncFromEmployeeDeleted($employeeId);
        }

        return $deleted;
    }

    public function findById(int $id): ?EmployeeEntity
    {
        $model = Employee::query()->with(['job', 'user', 'branch'])->find($id);

        return $model !== null ? EmployeeMapper::toEntity($model) : null;
    }

    public function findByUserId(int $userId): ?EmployeeEntity
    {
        $model = Employee::query()->with(['job', 'user', 'branch'])->where('user_id', $userId)->first();

        return $model !== null ? EmployeeMapper::toEntity($model) : null;
    }

    /**
     * @return PaginatedResult<int, EmployeeEntity>
     */
    public function paginate(int $perPage = 15, ?int $branchId = null, ?string $search = null, ?int $jobId = null): PaginatedResult
    {
        $query = Employee::query()->with(['job', 'user', 'branch'])->latest();

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        // Server-side job filter + search (name / phone / job title)
        // applied before pagination, so counts (meta.total) and every
        // page agree — a «مدير نظام» is findable and filterable by
        // his job like any other employee (2026-12-23).
        if ($jobId !== null) {
            $query->where('job_id', $jobId);
        }

        if ($search !== null && trim($search) !== '') {
            $term = '%'.trim($search).'%';
            $query->where(function ($q) use ($term): void {
                $q->whereHas('user', fn ($u) => $u->where('full_name', 'like', $term)
                    ->orWhere('phone', 'like', $term))
                    ->orWhereHas('job', fn ($j) => $j->where('name', 'like', $term));
            });
        }

        $paginator = $query->paginate($perPage);

        $paginator->setCollection(
            $paginator->getCollection()->map(
                fn (Employee $model): EmployeeEntity => EmployeeMapper::toEntity($model),
            ),
        );

        return new PaginatedResult(
            items: $paginator->items(),
            total: $paginator->total(),
            perPage: $paginator->perPage(),
            currentPage: $paginator->currentPage(),
        );
    }

    /**
     * @return list<EmployeeEntity>
     */
    public function listByBranch(int $branchId): array
    {
        return Employee::query()
            ->with(['job', 'user', 'branch'])
            ->where('branch_id', $branchId)
            ->latest()
            ->get()
            ->map(fn (Employee $model): EmployeeEntity => EmployeeMapper::toEntity($model))
            ->all();
    }
}
