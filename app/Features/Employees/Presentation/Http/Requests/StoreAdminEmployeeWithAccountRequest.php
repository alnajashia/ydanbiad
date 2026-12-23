<?php

namespace App\Features\Employees\Presentation\Http\Requests;

use App\Features\Employees\Application\Support\JobRoleResolver;
use App\Features\Employees\Infrastructure\Persistence\Models\Job;
use Illuminate\Validation\Rule;

/**
 * Admin one-step employee creation (Ahmed, 2026-12-17): the system
 * admin either picks an existing account or enters the person's data
 * in the same form; this request covers the second mode — account +
 * employee profile together, branch chosen explicitly, any job
 * (including «مدير فرع») allowed. Role is derived from the job.
 * «مدير نظام» (2026-12-23) is the one job with no branch required:
 * a system admin is an employee with branch_id = null allowed.
 */
class StoreAdminEmployeeWithAccountRequest extends StoreBranchEmployeeRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $jobName = $this->input('job_name');
        if (! is_string($jobName) || $jobName === '') {
            $jobId = $this->input('job_id');
            $jobName = $jobId !== null ? Job::query()->whereKey($jobId)->value('name') : null;
        }

        return array_merge(parent::rules(), [
            'branch_id' => JobRoleResolver::isAdminJobName(is_string($jobName) ? $jobName : null)
                ? ['nullable', 'integer', Rule::exists('branches', 'id')]
                : ['required', 'integer', Rule::exists('branches', 'id')],
        ]);
    }
}
