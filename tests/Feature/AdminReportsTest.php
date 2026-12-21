<?php

use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\City;
use App\Features\Customers\Infrastructure\Persistence\Models\Customer;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Users\Domain\Enums\UserStatus;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function reportsBranch(string $name, string $status = 'active'): Branch
{
    $city = City::query()->firstOrCreate(['name_ar' => 'صنعاء'], ['name_en' => 'Sanaa']);

    return Branch::query()->create([
        'name' => $name,
        'status' => $status,
        'city_id' => $city->id,
    ]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function reportsShipment(array $attributes = []): Shipment
{
    $createdAt = $attributes['created_at'] ?? null;
    unset($attributes['created_at']);

    $defaults = [
        'tracking_number' => 'YB-RPT-'.strtoupper(uniqid()),
        'status' => 'awaiting_pickup',
        'recipient_name' => 'مستلم تجريبي',
        'recipient_phone' => '777000111',
        'total_weight' => 1.0,
        'total_price' => 1000,
    ];

    // A customer factory also creates its user — only pay that cost
    // when the caller did not pin a customer.
    if (! isset($attributes['customer_id'])) {
        $defaults['customer_id'] = Customer::factory()->create()->id;
    }

    $shipment = Shipment::query()->create(array_merge($defaults, $attributes));

    if ($createdAt !== null) {
        Shipment::query()->whereKey($shipment->id)
            ->update(['created_at' => $createdAt, 'updated_at' => $createdAt]);
        $shipment->refresh();
    }

    return $shipment;
}

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
});

afterEach(function () {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

test('the dashboard reports exact totals, role and status breakdowns, and revenue windows', function () {
    Carbon::setTestNow('2026-12-15 12:00:00');
    CarbonImmutable::setTestNow('2026-12-15 12:00:00');

    User::factory()->create();
    // Role-count fixtures only; profiles would add a default branch
    // and break the exact branch totals below.
    User::factory()->employee(withProfile: false)->create();
    User::factory()->courier(withProfile: false)->create();
    User::factory()->driver(withProfile: false)->create();
    User::factory()->count(2)->create(['status' => UserStatus::Suspended]);

    $branchA = reportsBranch('Branch A');
    $branchB = reportsBranch('Branch B');
    reportsBranch('Branch C', 'inactive');

    // One shared customer for all shipments; its factory-created user
    // is the second active customer, keeping user totals exact.
    $customer = Customer::factory()->create();

    reportsShipment(['customer_id' => $customer->id, 'status' => 'delivered', 'total_price' => 1000, 'sender_branch_id' => $branchA->id, 'receiver_branch_id' => $branchB->id, 'created_at' => '2026-12-15 08:00:00']);
    reportsShipment(['customer_id' => $customer->id, 'status' => 'delivered', 'total_price' => 2000, 'sender_branch_id' => $branchA->id, 'receiver_branch_id' => $branchB->id, 'created_at' => '2026-12-02 10:00:00']);
    reportsShipment(['customer_id' => $customer->id, 'status' => 'in_transit', 'total_price' => 3000, 'sender_branch_id' => $branchA->id, 'receiver_branch_id' => $branchB->id, 'created_at' => '2026-11-20 10:00:00']);
    reportsShipment(['customer_id' => $customer->id, 'status' => 'cancelled', 'total_price' => 9000, 'sender_branch_id' => $branchA->id, 'receiver_branch_id' => $branchB->id, 'created_at' => '2026-12-15 09:00:00']);
    reportsShipment(['customer_id' => $customer->id, 'status' => 'awaiting_pickup', 'total_price' => 500, 'sender_branch_id' => $branchA->id, 'receiver_branch_id' => $branchB->id, 'created_at' => '2026-12-15 10:00:00']);

    Sanctum::actingAs($this->admin);

    $this->getJson('/api/admin/dashboard')
        ->assertOk()
        ->assertJsonPath('dashboard.users.total', 8)
        ->assertJsonPath('dashboard.users.by_role.admin', 1)
        ->assertJsonPath('dashboard.users.by_role.customer', 4)
        ->assertJsonPath('dashboard.users.by_role.employee', 1)
        ->assertJsonPath('dashboard.users.by_role.courier', 1)
        ->assertJsonPath('dashboard.users.by_role.driver', 1)
        ->assertJsonPath('dashboard.users.pending_activations', 2)
        ->assertJsonPath('dashboard.branches.active', 2)
        ->assertJsonPath('dashboard.shipments.total', 5)
        ->assertJsonPath('dashboard.shipments.by_status.delivered', 2)
        ->assertJsonPath('dashboard.shipments.by_status.in_transit', 1)
        ->assertJsonPath('dashboard.shipments.by_status.cancelled', 1)
        ->assertJsonPath('dashboard.shipments.by_status.awaiting_pickup', 1)
        ->assertJsonPath('dashboard.shipments.by_status.at_source_branch', 0)
        ->assertJsonPath('dashboard.shipments.delivered', 2)
        ->assertJsonPath('dashboard.revenue.total', 6500)
        ->assertJsonPath('dashboard.revenue.today', 1500)
        ->assertJsonPath('dashboard.revenue.this_month', 3500);
});

test('the dashboard is zero-filled on an empty system', function () {
    Sanctum::actingAs($this->admin);

    $this->getJson('/api/admin/dashboard')
        ->assertOk()
        ->assertJsonPath('dashboard.users.total', 1)
        ->assertJsonPath('dashboard.users.by_role.customer', 0)
        ->assertJsonPath('dashboard.users.pending_activations', 0)
        ->assertJsonPath('dashboard.branches.active', 0)
        ->assertJsonPath('dashboard.shipments.total', 0)
        ->assertJsonPath('dashboard.shipments.by_status.delivered', 0)
        ->assertJsonPath('dashboard.revenue.total', 0);
});

test('the branch performance report attributes activity and revenue per branch', function () {
    $branchA = reportsBranch('Branch A');
    $branchB = reportsBranch('Branch B');
    $branchC = reportsBranch('Branch C', 'inactive');

    foreach (range(1, 2) as $ignored) {
        $employeeUser = User::factory()->employee(withProfile: false)->create();
        Employee::factory()->create(['user_id' => $employeeUser->id, 'branch_id' => $branchA->id]);
    }

    $suspendedEmployeeUser = User::factory()->employee(withProfile: false)->create(['status' => UserStatus::Suspended]);
    Employee::factory()->create(['user_id' => $suspendedEmployeeUser->id, 'branch_id' => $branchA->id]);

    $branchBEmployee = User::factory()->employee(withProfile: false)->create();
    Employee::factory()->create(['user_id' => $branchBEmployee->id, 'branch_id' => $branchB->id]);

    reportsShipment(['status' => 'delivered', 'total_price' => 1000, 'sender_branch_id' => $branchA->id, 'receiver_branch_id' => $branchB->id]);
    reportsShipment(['status' => 'delivered', 'total_price' => 2000, 'sender_branch_id' => $branchA->id, 'receiver_branch_id' => $branchB->id]);
    reportsShipment(['status' => 'in_transit', 'total_price' => 3000, 'sender_branch_id' => $branchA->id, 'receiver_branch_id' => $branchB->id]);
    reportsShipment(['status' => 'awaiting_pickup', 'total_price' => 500, 'sender_branch_id' => $branchA->id, 'receiver_branch_id' => $branchB->id]);
    reportsShipment(['status' => 'at_source_branch', 'total_price' => 1500, 'sender_branch_id' => $branchB->id, 'receiver_branch_id' => $branchA->id]);
    reportsShipment(['status' => 'cancelled', 'total_price' => 4000, 'sender_branch_id' => $branchB->id, 'receiver_branch_id' => $branchA->id]);

    Sanctum::actingAs($this->admin);

    $rows = collect($this->getJson('/api/admin/reports/branches')
        ->assertOk()
        ->json('data'))
        ->keyBy('branch_id');

    expect($rows)->toHaveCount(3);

    expect($rows[$branchA->id]['shipments_sent'])->toBe(4)
        ->and($rows[$branchA->id]['shipments_received'])->toBe(2)
        ->and($rows[$branchA->id]['delivered_shipments'])->toBe(0)
        ->and($rows[$branchA->id]['in_progress_shipments'])->toBe(1)
        ->and((float) $rows[$branchA->id]['revenue'])->toBe(1500.0)
        ->and($rows[$branchA->id]['active_employees'])->toBe(2);

    expect($rows[$branchB->id]['shipments_sent'])->toBe(2)
        ->and($rows[$branchB->id]['shipments_received'])->toBe(4)
        ->and($rows[$branchB->id]['delivered_shipments'])->toBe(2)
        ->and($rows[$branchB->id]['in_progress_shipments'])->toBe(2)
        ->and((float) $rows[$branchB->id]['revenue'])->toBe(6500.0)
        ->and($rows[$branchB->id]['active_employees'])->toBe(1);

    expect($rows[$branchC->id]['shipments_sent'])->toBe(0)
        ->and($rows[$branchC->id]['shipments_received'])->toBe(0)
        ->and((float) $rows[$branchC->id]['revenue'])->toBe(0.0)
        ->and($rows[$branchC->id]['active_employees'])->toBe(0)
        ->and($rows[$branchC->id]['branch_status'])->toBe('inactive');
});

test('the shipments report filters and summarizes the same filtered set', function () {
    $branchA = reportsBranch('Branch A');
    $branchB = reportsBranch('Branch B');
    $branchC = reportsBranch('Branch C');

    reportsShipment(['status' => 'delivered', 'total_weight' => 2.0, 'total_price' => 1000, 'sender_branch_id' => $branchA->id, 'receiver_branch_id' => $branchB->id, 'created_at' => '2026-12-01 09:00:00']);
    reportsShipment(['status' => 'awaiting_pickup', 'total_weight' => 3.0, 'total_price' => 2000, 'sender_branch_id' => $branchA->id, 'receiver_branch_id' => $branchB->id, 'created_at' => '2026-12-05 09:00:00']);
    reportsShipment(['status' => 'in_transit', 'total_weight' => 1.5, 'total_price' => 1500, 'sender_branch_id' => $branchB->id, 'receiver_branch_id' => $branchA->id, 'created_at' => '2026-12-10 09:00:00']);
    reportsShipment(['status' => 'delivered', 'total_weight' => 4.0, 'total_price' => 2500, 'sender_branch_id' => $branchA->id, 'receiver_branch_id' => $branchC->id, 'created_at' => '2026-11-15 09:00:00']);
    reportsShipment(['status' => 'cancelled', 'total_weight' => 1.0, 'total_price' => 700, 'sender_branch_id' => $branchB->id, 'receiver_branch_id' => $branchC->id, 'created_at' => '2026-12-12 09:00:00']);

    Sanctum::actingAs($this->admin);

    $this->getJson('/api/admin/reports/shipments')
        ->assertOk()
        ->assertJsonPath('summary.count', 5)
        ->assertJsonPath('summary.total_weight', 11.5)
        ->assertJsonPath('summary.total_price', 7700)
        ->assertJsonPath('meta.total', 5);

    $this->getJson('/api/admin/reports/shipments?status=delivered')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('summary.count', 2)
        ->assertJsonPath('summary.total_weight', 6)
        ->assertJsonPath('summary.total_price', 3500);

    $this->getJson("/api/admin/reports/shipments?branch_id={$branchA->id}")
        ->assertOk()
        ->assertJsonPath('summary.count', 4)
        ->assertJsonPath('meta.total', 4);

    $this->getJson('/api/admin/reports/shipments?from=2026-12-01&to=2026-12-31')
        ->assertOk()
        ->assertJsonPath('summary.count', 4)
        ->assertJsonPath('summary.total_price', 5200);

    $this->getJson('/api/admin/reports/shipments?per_page=2')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.last_page', 3)
        ->assertJsonPath('meta.total', 5);
});

test('the shipments report summary is a bare aggregate query MySQL accepts', function () {
    // Regression: the summary clone used to inherit withCount() and
    // latest(), so its SELECT carried `shipments`.* and the
    // parcels_count subselect next to COUNT(*)/SUM(...) — SQLite
    // tolerates that, MySQL rejects it under only_full_group_by
    // (error 1140) and the admin Shipments page 500s. Assert on the
    // generated SQL, since the test database cannot raise the error.
    reportsShipment(['total_weight' => 2.0, 'total_price' => 1000]);

    Sanctum::actingAs($this->admin);

    DB::enableQueryLog();
    $this->getJson('/api/admin/reports/shipments')
        ->assertOk()
        ->assertJsonPath('summary.count', 1);
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    $aggregate = $queries->first(fn (string $sql) => str_contains($sql, 'aggregate_count'));
    expect($aggregate)->not->toBeNull()
        ->and($aggregate)->not->toContain('parcels_count')
        ->and($aggregate)->not->toContain('.*');
});

test('the shipments report rejects invalid filters', function () {
    Sanctum::actingAs($this->admin);

    $this->getJson('/api/admin/reports/shipments?status=bogus')->assertUnprocessable();
    $this->getJson('/api/admin/reports/shipments?from=2026-12-10&to=2026-12-01')->assertUnprocessable();
    $this->getJson('/api/admin/reports/shipments?branch_id=999999')->assertUnprocessable();
});

test('the revenue report builds zero-filled day and month series excluding cancelled shipments', function () {
    reportsShipment(['status' => 'delivered', 'total_price' => 700, 'created_at' => '2026-11-10 09:00:00']);
    reportsShipment(['status' => 'delivered', 'total_price' => 1000, 'created_at' => '2026-12-01 09:00:00']);
    reportsShipment(['status' => 'awaiting_pickup', 'total_price' => 500, 'created_at' => '2026-12-01 18:00:00']);
    reportsShipment(['status' => 'cancelled', 'total_price' => 9999, 'created_at' => '2026-12-01 12:00:00']);
    reportsShipment(['status' => 'in_transit', 'total_price' => 2000, 'created_at' => '2026-12-03 09:00:00']);

    Sanctum::actingAs($this->admin);

    $this->getJson('/api/admin/reports/revenue?group_by=day&from=2026-12-01&to=2026-12-03')
        ->assertOk()
        ->assertJsonPath('group_by', 'day')
        ->assertJsonPath('from', '2026-12-01')
        ->assertJsonPath('to', '2026-12-03')
        ->assertJsonPath('data.0.period', '2026-12-01')
        ->assertJsonPath('data.0.shipments', 2)
        ->assertJsonPath('data.0.revenue', 1500)
        ->assertJsonPath('data.1.period', '2026-12-02')
        ->assertJsonPath('data.1.shipments', 0)
        ->assertJsonPath('data.1.revenue', 0)
        ->assertJsonPath('data.2.period', '2026-12-03')
        ->assertJsonPath('data.2.shipments', 1)
        ->assertJsonPath('data.2.revenue', 2000);

    $this->getJson('/api/admin/reports/revenue?group_by=month&from=2026-11-01&to=2026-12-31')
        ->assertOk()
        ->assertJsonPath('group_by', 'month')
        ->assertJsonPath('data.0.period', '2026-11')
        ->assertJsonPath('data.0.shipments', 1)
        ->assertJsonPath('data.0.revenue', 700)
        ->assertJsonPath('data.1.period', '2026-12')
        ->assertJsonPath('data.1.shipments', 3)
        ->assertJsonPath('data.1.revenue', 3500);

    $this->getJson('/api/admin/reports/revenue?group_by=year')->assertUnprocessable();
    $this->getJson('/api/admin/reports/revenue')->assertOk()->assertJsonPath('group_by', 'day');
});

test('admin reports are forbidden for non-admin roles and guests', function () {
    $employee = User::factory()->employee()->create();
    $customer = User::factory()->create();

    foreach (['/api/admin/dashboard', '/api/admin/reports/branches', '/api/admin/reports/shipments', '/api/admin/reports/revenue'] as $url) {
        Sanctum::actingAs($employee);
        $this->getJson($url)->assertForbidden();

        Sanctum::actingAs($customer);
        $this->getJson($url)->assertForbidden();
    }
});

test('guests cannot access admin reports', function () {
    $this->getJson('/api/admin/dashboard')->assertUnauthorized();
    $this->getJson('/api/admin/reports/branches')->assertUnauthorized();
});
