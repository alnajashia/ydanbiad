<?php

namespace App\Features\Reports\Application\UseCases;

use App\Features\Reports\Application\DTOs\ShipmentReportFilterDTO;
use App\Features\Reports\Domain\Repositories\ReportRepositoryInterface;
use App\Shared\Domain\Pagination\PaginatedResult;

class GetShipmentsReportUseCase
{
    public function __construct(
        private readonly ReportRepositoryInterface $reports,
    ) {}

    /**
     * @return array{shipments: PaginatedResult<int, mixed>, summary: array{count: int, total_weight: float, total_price: float}}
     */
    public function execute(ShipmentReportFilterDTO $filter): array
    {
        return $this->reports->shipmentsReport($filter);
    }
}
