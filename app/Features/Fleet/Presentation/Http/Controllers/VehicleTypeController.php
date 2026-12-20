<?php

namespace App\Features\Fleet\Presentation\Http\Controllers;

use App\Features\Fleet\Infrastructure\Persistence\Models\Vehicle;
use App\Features\Fleet\Infrastructure\Persistence\Models\VehicleType;
use App\Features\Fleet\Presentation\Http\Requests\StoreVehicleTypeRequest;
use App\Features\Fleet\Presentation\Http\Resources\VehicleTypeResource;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The vehicle-type catalog (شاحنة / هيلوكس / دراجة نارية + whatever
 * the admin adds). Admin-only via the route group.
 */
class VehicleTypeController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => VehicleTypeResource::collection(
                VehicleType::query()->orderBy('id')->get(),
            ),
        ]);
    }

    public function store(StoreVehicleTypeRequest $request): JsonResponse
    {
        $nameEn = $request->validated('name_en');
        $code = $nameEn !== null && $nameEn !== ''
            ? Str::slug($nameEn, '_')
            : 'custom_'.Str::lower(Str::random(8));

        if (VehicleType::query()->where('code', $code)->exists()) {
            $code .= '_'.Str::lower(Str::random(4));
        }

        $type = VehicleType::query()->create([
            'code' => $code,
            'name_ar' => $request->validated('name_ar'),
            'name_en' => $nameEn,
        ]);

        return response()->json([
            'message' => 'Vehicle type created successfully.',
            'vehicle_type' => new VehicleTypeResource($type),
        ], 201);
    }

    public function destroy(int $vehicleType): JsonResponse
    {
        $type = VehicleType::query()->find($vehicleType);

        if ($type === null) {
            abort(404);
        }

        if (Vehicle::query()->where('type', $type->code)->exists()) {
            throw ValidationException::withMessages([
                'vehicle_type' => [__('errors.vehicle_type_in_use')],
            ]);
        }

        $type->delete();

        return response()->json(['message' => 'Vehicle type deleted successfully.']);
    }
}
