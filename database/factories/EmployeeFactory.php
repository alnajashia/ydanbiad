<?php

namespace Database\Factories;

use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\City;
use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Employees\Infrastructure\Persistence\Models\Job;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/**
 * @extends Factory<Employee>
 */
class EmployeeFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     *
     * @var class-string<Employee>
     */
    protected $model = Employee::class;

    /**
     * One profile per user (unique user_id): when the staff factory
     * states already created the profile, an explicit
     * Employee::factory()->create(['user_id' => ..., 'branch_id' => ...])
     * in a test adjusts that profile instead of inserting a second.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function create($attributes = [], ?Model $parent = null)
    {
        if (is_array($attributes) && isset($attributes['user_id'])) {
            $existing = Employee::query()->where('user_id', $attributes['user_id'])->first();

            if ($existing !== null) {
                $existing->update(collect($attributes)->except('user_id')->all());

                return $existing->fresh();
            }
        }

        return parent::create($attributes, $parent);
    }

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->state(['role' => UserRole::Employee]),
            'branch_id' => function (): int {
                $city = City::query()->firstOrCreate(
                    ['name_ar' => 'صنعاء'],
                    ['name_en' => 'Sanaa'],
                );

                return Branch::query()->firstOrCreate(
                    ['name' => 'فرع صنعاء الرئيسي'],
                    [
                        'status' => 'active',
                        'city_id' => $city->id,
                    ],
                )->id;
            },
            'job_id' => Job::factory(),
            'employee_number' => fake()->unique()->numerify('EMP-#####'),
        ];
    }
}
