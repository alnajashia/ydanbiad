<?php

namespace App\Features\Fleet\Presentation\Http\Controllers;

use App\Features\Fleet\Application\Services\DriverService;
use App\Features\Fleet\Presentation\Http\Resources\DriverResource;
use App\Http\Controllers\Controller;
use App\Http\Support\PaginatorAdapter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class DriverController extends Controller
{
    public function __construct(
        private readonly DriverService $driverService,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(max($request->integer('per_page', 15), 1), 100);

        return DriverResource::collection(PaginatorAdapter::toLengthAwarePaginator($this->driverService->paginate($perPage), $request));
    }
}
