<?php

namespace App\Features\Reports\Domain\Repositories;

use App\Features\Reports\Application\DTOs\RevenueReportFilterDTO;
use App\Features\Reports\Application\DTOs\ShipmentReportFilterDTO;
use App\Features\Reports\Domain\Entities\BranchPerformanceEntity;
use App\Features\Reports\Domain\Entities\DashboardSummaryEntity;
use App\Features\Reports\Domain\Entities\RevenuePointEntity;
use App\Shared\Domain\Pagination\PaginatedResult;

interface ReportRepositoryInterface
{
    public function dashboardSummary(): DashboardSummaryEntity;

    /**
     * One row per branch (branches without any activity included).
     *
     * @return list<BranchPerformanceEntity>
     */
    public function branchPerformance(): array;

    /**
     * The shipments list reuses the Customers shipment representation in
     * the Presentation layer; the Domain contract stays persistence-
     * agnostic (items are opaque here, BE-001). The summary aggregates
     * the exact same filtered set.
     *
     * @return array{shipments: PaginatedResult<int, mixed>, summary: array{count: int, total_weight: float, total_price: float}}
     */
    public function shipmentsReport(ShipmentReportFilterDTO $filter): array;

    /**
     * Contiguous series (missing periods filled with zeros) over the
     * requested range.
     *
     * @return list<RevenuePointEntity>
     */
    public function revenueSeries(RevenueReportFilterDTO $filter): array;
}
