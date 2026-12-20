<?php

namespace App\Features\Reports\Infrastructure\Persistence\Repositories;

use App\Features\Customers\Domain\Enums\BranchStatus;
use App\Features\Customers\Domain\Enums\ShipmentStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Reports\Application\DTOs\RevenueReportFilterDTO;
use App\Features\Reports\Application\DTOs\ShipmentReportFilterDTO;
use App\Features\Reports\Domain\Entities\BranchPerformanceEntity;
use App\Features\Reports\Domain\Entities\DashboardSummaryEntity;
use App\Features\Reports\Domain\Entities\RevenuePointEntity;
use App\Features\Reports\Domain\Enums\RevenueGroupBy;
use App\Features\Reports\Domain\Repositories\ReportRepositoryInterface;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Domain\Enums\UserStatus;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use App\Shared\Domain\Pagination\PaginatedResult;
use Illuminate\Database\Eloquent\Builder;

class EloquentReportRepository implements ReportRepositoryInterface
{
    public function dashboardSummary(): DashboardSummaryEntity
    {
        $usersByRole = $this->groupedCounts(User::query(), 'role', UserRole::cases());
        $shipmentsByStatus = $this->groupedCounts(Shipment::query(), 'status', ShipmentStatus::cases());

        $now = CarbonImmutable::now();

        // Single conditional aggregation instead of 3 separate full-table scans on shipments.
        $revenues = $this->revenueQuery()
            ->selectRaw(
                'COALESCE(SUM(total_price), 0) as total_revenue, '
                .'COALESCE(SUM(CASE WHEN created_at BETWEEN ? AND ? THEN total_price ELSE 0 END), 0) as today_revenue, '
                .'COALESCE(SUM(CASE WHEN created_at BETWEEN ? AND ? THEN total_price ELSE 0 END), 0) as month_revenue',
                [
                    $now->startOfDay(),
                    $now->endOfDay(),
                    $now->startOfMonth(),
                    $now->endOfMonth(),
                ],
            )
            ->first();

        return new DashboardSummaryEntity(
            totalUsers: array_sum($usersByRole),
            usersByRole: $usersByRole,
            pendingActivations: User::query()->where('status', UserStatus::Suspended)->count(),
            activeBranches: Branch::query()->where('status', BranchStatus::Active)->count(),
            totalShipments: array_sum($shipmentsByStatus),
            shipmentsByStatus: $shipmentsByStatus,
            deliveredShipments: $shipmentsByStatus[ShipmentStatus::Delivered->value],
            totalRevenue: (float) ($revenues?->total_revenue ?? 0),
            todayRevenue: (float) ($revenues?->today_revenue ?? 0),
            thisMonthRevenue: (float) ($revenues?->month_revenue ?? 0),
        );
    }

    /**
     * Attribution rules: "sent" counts at the sender branch; "received",
     * "delivered", "in progress" and revenue count at the receiver
     * branch. Revenue follows the system-wide definition (sum of
     * total_price over non-cancelled shipments; pre-receipt shipments
     * have no price yet and contribute nothing). In progress = received
     * shipments in a non-terminal status (not delivered/cancelled).
     * Active employees = employee profiles at the branch
     * whose user account is active.
     *
     * @return list<BranchPerformanceEntity>
     */
    public function branchPerformance(): array
    {
        $branches = Branch::query()->orderBy('name')->get();

        $sentByBranch = Shipment::query()
            ->selectRaw('sender_branch_id, COUNT(*) as aggregate')
            ->whereNotNull('sender_branch_id')
            ->groupBy('sender_branch_id')
            ->pluck('aggregate', 'sender_branch_id');

        $terminal = [
            ShipmentStatus::Delivered->value,
            ShipmentStatus::Cancelled->value,
        ];

        $receivedByBranch = Shipment::query()
            ->selectRaw(implode(', ', [
                'receiver_branch_id',
                'COUNT(*) as received',
                'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as delivered',
                'SUM(CASE WHEN status NOT IN (?, ?) THEN 1 ELSE 0 END) as in_progress',
                'SUM(CASE WHEN status != ? THEN total_price ELSE 0 END) as revenue',
            ]), [
                ShipmentStatus::Delivered->value,
                ...$terminal,
                ShipmentStatus::Cancelled->value,
            ])
            ->whereNotNull('receiver_branch_id')
            ->groupBy('receiver_branch_id')
            ->get()
            ->keyBy('receiver_branch_id');

        $activeEmployeesByBranch = Employee::query()
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->where('users.status', UserStatus::Active->value)
            ->selectRaw('employees.branch_id, COUNT(*) as aggregate')
            ->groupBy('employees.branch_id')
            ->pluck('aggregate', 'employees.branch_id');

        return $branches
            ->map(function (Branch $branch) use ($sentByBranch, $receivedByBranch, $activeEmployeesByBranch): BranchPerformanceEntity {
                $received = $receivedByBranch->get($branch->id);

                return new BranchPerformanceEntity(
                    branchId: $branch->id,
                    branchName: $branch->name,
                    branchStatus: $branch->status,
                    shipmentsSent: (int) ($sentByBranch[$branch->id] ?? 0),
                    shipmentsReceived: (int) ($received?->received ?? 0),
                    deliveredShipments: (int) ($received?->delivered ?? 0),
                    inProgressShipments: (int) ($received?->in_progress ?? 0),
                    revenue: (float) ($received?->revenue ?? 0),
                    activeEmployees: (int) ($activeEmployeesByBranch[$branch->id] ?? 0),
                );
            })
            ->all();
    }

    /**
     * @return array{shipments: PaginatedResult<int, Shipment>, summary: array{count: int, total_weight: float, total_price: float}}
     */
    public function shipmentsReport(ShipmentReportFilterDTO $filter): array
    {
        // Filters only: the summary clone below must stay a bare
        // aggregate query. Adding withCount()/latest() before the
        // clone leaks `shipments.*` and the parcels_count subselect
        // into the aggregate SELECT, which MySQL rejects under
        // only_full_group_by (error 1140) even though SQLite
        // tolerates it.
        $query = Shipment::query();

        if ($filter->from !== null) {
            $query->where('created_at', '>=', $filter->from);
        }

        if ($filter->to !== null) {
            $query->where('created_at', '<=', $filter->to);
        }

        if ($filter->status !== null) {
            $query->where('status', $filter->status);
        }

        if ($filter->branchId !== null) {
            $query->where(function ($q) use ($filter): void {
                $q->where('sender_branch_id', $filter->branchId)
                    ->orWhere('receiver_branch_id', $filter->branchId);
            });
        }

        $summary = (clone $query)
            ->selectRaw('COUNT(*) as aggregate_count, COALESCE(SUM(total_weight), 0) as aggregate_weight, COALESCE(SUM(total_price), 0) as aggregate_price')
            ->first();

        $paginator = $query
            ->with(['senderBranch', 'receiverBranch'])
            ->withCount('parcels')
            ->latest()
            ->paginate($filter->perPage);

        return [
            'shipments' => new PaginatedResult(
                items: $paginator->items(),
                total: $paginator->total(),
                perPage: $paginator->perPage(),
                currentPage: $paginator->currentPage(),
            ),
            'summary' => [
                'count' => (int) ($summary?->aggregate_count ?? 0),
                'total_weight' => (float) ($summary?->aggregate_weight ?? 0),
                'total_price' => (float) ($summary?->aggregate_price ?? 0),
            ],
        ];
    }

    /**
     * Daily aggregates come from one grouped query (DATE() works on
     * both MySQL and SQLite); month grouping and zero-filling happen
     * in PHP so the series is contiguous for any range.
     *
     * @return list<RevenuePointEntity>
     */
    public function revenueSeries(RevenueReportFilterDTO $filter): array
    {
        $rows = $this->revenueQuery()
            ->whereBetween('created_at', [$filter->from, $filter->to])
            ->selectRaw('DATE(created_at) as period_day, COUNT(*) as shipments, COALESCE(SUM(total_price), 0) as revenue')
            ->groupBy('period_day')
            ->orderBy('period_day')
            ->get();

        $byDay = [];

        foreach ($rows as $row) {
            $day = $row->period_day instanceof DateTimeInterface
                ? $row->period_day->format('Y-m-d')
                : (string) $row->period_day;

            $byDay[$day] = [
                'shipments' => (int) $row->shipments,
                'revenue' => (float) $row->revenue,
            ];
        }

        if ($filter->groupBy === RevenueGroupBy::Month) {
            return $this->monthlySeries($filter, $byDay);
        }

        $points = [];
        $cursor = CarbonImmutable::instance($filter->from)->startOfDay();
        $lastDay = CarbonImmutable::instance($filter->to)->startOfDay();

        while ($cursor <= $lastDay) {
            $key = $cursor->format('Y-m-d');
            $points[] = new RevenuePointEntity(
                period: $key,
                shipments: $byDay[$key]['shipments'] ?? 0,
                revenue: $byDay[$key]['revenue'] ?? 0.0,
            );
            $cursor = $cursor->addDay();
        }

        return $points;
    }

    /**
     * @param  array<string, array{shipments: int, revenue: float}>  $byDay
     * @return list<RevenuePointEntity>
     */
    private function monthlySeries(RevenueReportFilterDTO $filter, array $byDay): array
    {
        $byMonth = [];

        foreach ($byDay as $day => $aggregate) {
            $month = substr($day, 0, 7);
            $byMonth[$month]['shipments'] = ($byMonth[$month]['shipments'] ?? 0) + $aggregate['shipments'];
            $byMonth[$month]['revenue'] = ($byMonth[$month]['revenue'] ?? 0.0) + $aggregate['revenue'];
        }

        $points = [];
        $cursor = CarbonImmutable::instance($filter->from)->startOfMonth();
        $lastMonth = CarbonImmutable::instance($filter->to)->startOfMonth();

        while ($cursor <= $lastMonth) {
            $key = $cursor->format('Y-m');
            $points[] = new RevenuePointEntity(
                period: $key,
                shipments: $byMonth[$key]['shipments'] ?? 0,
                revenue: $byMonth[$key]['revenue'] ?? 0.0,
            );
            $cursor = $cursor->addMonth();
        }

        return $points;
    }

    /**
     * The system-wide revenue definition: total_price summed over all
     * shipments that were not cancelled.
     */
    private function revenueQuery(): Builder
    {
        return Shipment::query()
            ->where('status', '!=', ShipmentStatus::Cancelled->value);
    }

    /**
     * Counts grouped by an enum column, zero-filled for every case.
     *
     * @param  list<BackedEnum>  $cases
     * @return array<string, int>
     */
    private function groupedCounts(mixed $query, string $column, array $cases): array
    {
        $allowedColumns = ['status', 'role', 'warehouse_state', 'pickup_method'];
        if (! in_array($column, $allowedColumns, true)) {
            throw new \InvalidArgumentException("Disallowed group column: {$column}");
        }

        $counts = [];

        foreach ($cases as $case) {
            $counts[$case->value] = 0;
        }

        $rows = $query
            ->selectRaw("{$column}, COUNT(*) as aggregate")
            ->groupBy($column)
            ->get();

        foreach ($rows as $row) {
            $value = $row->{$column};
            $key = $value instanceof BackedEnum ? $value->value : (string) $value;

            if (array_key_exists($key, $counts)) {
                $counts[$key] = (int) $row->aggregate;
            }
        }

        return $counts;
    }
}
