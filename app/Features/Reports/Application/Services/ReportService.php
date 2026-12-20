<?php

namespace App\Features\Reports\Application\Services;

use App\Features\Reports\Application\DTOs\RevenueReportFilterDTO;
use App\Features\Reports\Application\DTOs\ShipmentReportFilterDTO;
use App\Features\Reports\Application\UseCases\GetBranchPerformanceUseCase;
use App\Features\Reports\Application\UseCases\GetDashboardSummaryUseCase;
use App\Features\Reports\Application\UseCases\GetRevenueReportUseCase;
use App\Features\Reports\Application\UseCases\GetShipmentsReportUseCase;
use App\Features\Reports\Domain\Entities\BranchPerformanceEntity;
use App\Features\Reports\Domain\Entities\DashboardSummaryEntity;
use App\Features\Reports\Domain\Entities\RevenuePointEntity;
use App\Shared\Domain\Pagination\PaginatedResult;

class ReportService
{
    public function __construct(
        private readonly GetDashboardSummaryUseCase $dashboardSummary,
        private readonly GetBranchPerformanceUseCase $branchPerformance,
        private readonly GetShipmentsReportUseCase $shipmentsReport,
        private readonly GetRevenueReportUseCase $revenueReport,
    ) {}

    public function dashboard(): DashboardSummaryEntity
    {
        return $this->dashboardSummary->execute();
    }

    /**
     * @return list<BranchPerformanceEntity>
     */
    public function branchPerformance(): array
    {
        return $this->branchPerformance->execute();
    }

    /**
     * @return array{shipments: PaginatedResult<int, mixed>, summary: array{count: int, total_weight: float, total_price: float}}
     */
    public function shipmentsReport(ShipmentReportFilterDTO $filter): array
    {
        return $this->shipmentsReport->execute($filter);
    }

    /**
     * @return list<RevenuePointEntity>
     */
    public function revenueReport(RevenueReportFilterDTO $filter): array
    {
        return $this->revenueReport->execute($filter);
    }
}
