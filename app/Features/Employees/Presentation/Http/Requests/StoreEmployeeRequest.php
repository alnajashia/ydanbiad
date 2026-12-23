<?php

namespace App\Features\Employees\Presentation\Http\Requests;

use App\Features\Employees\Application\Support\JobRoleResolver;
use App\Features\Employees\Infrastructure\Persistence\Models\Job;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        // «مدير نظام» needs no branch (2026-12-23); every other job does.
        $jobName = $this->input('job_id') !== null
            ? Job::query()->whereKey($this->input('job_id'))->value('name')
            : null;

        return [
            'user_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id'),
                Rule::unique('employees', 'user_id'),
            ],
            'branch_id' => JobRoleResolver::isAdminJobName(is_string($jobName) ? $jobName : null)
                ? ['nullable', 'integer', Rule::exists('branches', 'id')]
                : ['required', 'integer', Rule::exists('branches', 'id')],
            'job_id' => ['required', 'integer', Rule::exists('jobs', 'id')],
            'employee_number' => ['nullable', 'string', 'max:50', Rule::unique('employees', 'employee_number')],
        ];
    }
}
