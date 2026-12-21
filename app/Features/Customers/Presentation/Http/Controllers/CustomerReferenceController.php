<?php

namespace App\Features\Customers\Presentation\Http\Controllers;

use App\Features\Customers\Application\Services\ReferenceDataVersion;
use App\Features\Customers\Domain\Enums\BranchStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\City;
use App\Features\Customers\Infrastructure\Persistence\Models\ParcelTypeModel;
use App\Features\Customers\Infrastructure\Persistence\Models\ShippingPrice;
use App\Http\Controllers\Controller;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

/**
 * Public reference data for the customer app (cities, branches,
 * prices, parcel types).
 *
 * Freshness contract: every mutation of those records bumps the
 * reference version (ReferenceDataObserver). Lists are cached under
 * a version-keyed key, so the first read after a change rebuilds
 * immediately — never a stale list for the old 10-minute TTL.
 * Responses carry `X-Reference-Version` + `ETag`; a request with a
 * matching `If-None-Match` gets a bodyless 304, and
 * GET /customer/reference/version is the cheap "did anything
 * change?" check. No heavy polling needed on the client.
 */
class CustomerReferenceController extends Controller
{
    private const REFERENCE_TTL_SECONDS = 600;

    /**
     * Tiny version probe: one cache read, no database query.
     */
    public function version(): JsonResponse
    {
        $version = ReferenceDataVersion::current();

        return response()->json(['version' => $version])
            ->header('X-Reference-Version', (string) $version)
            ->header('Cache-Control', 'no-store');
    }

    public function cities(Request $request): JsonResponse|Response
    {
        return $this->reference($request, 'cities', function () {
            return City::query()
                ->with(['districts' => fn ($q) => $q->orderBy('name_ar')])
                ->orderBy('name_ar')
                ->get()
                ->toArray();
        });
    }

    public function branches(Request $request): JsonResponse|Response
    {
        return $this->reference($request, 'branches', function () {
            $items = Branch::query()
                ->with(['city', 'district'])
                ->where('status', BranchStatus::Active->value)
                ->orderBy('name')
                ->get();

            // delivery_price is resolved live (district, else city) —
            // there is no branch-level price column to go stale.
            $items->each(fn (Branch $branch) => $branch->setAttribute(
                'delivery_price',
                $branch->district?->delivery_price ?? $branch->city?->delivery_price,
            ));

            return $items->toArray();
        });
    }

    public function prices(Request $request): JsonResponse|Response
    {
        return $this->reference($request, 'prices', function () {
            return ShippingPrice::query()
                ->with(['sourceCity', 'destinationCity'])
                ->orderBy('source_city_id')
                ->get()
                ->toArray();
        });
    }

    public function parcelTypes(Request $request): JsonResponse|Response
    {
        return $this->reference($request, 'parcel_types', function () {
            return ParcelTypeModel::query()->orderBy('id')->get()->toArray();
        });
    }

    /**
     * Serve one reference list version-keyed, with ETag revalidation.
     *
     * @param  Closure(): array<int, mixed>  $loader
     */
    private function reference(Request $request, string $resource, Closure $loader): JsonResponse|Response
    {
        $version = ReferenceDataVersion::current();
        $etag = ReferenceDataVersion::etag($resource, $version);

        $headers = [
            'ETag' => $etag,
            'X-Reference-Version' => (string) $version,
            // Always revalidate: the ETag makes that a cheap 304
            // until a mutation bumps the version.
            'Cache-Control' => 'public, max-age=0, must-revalidate',
        ];

        if ($this->etagMatches($request, $etag)) {
            return response('', 304)->withHeaders($headers);
        }

        $data = Cache::remember(
            "reference:{$resource}:v{$version}",
            self::REFERENCE_TTL_SECONDS,
            $loader,
        );

        return response()->json(['data' => $data, 'version' => $version])
            ->withHeaders($headers);
    }

    private function etagMatches(Request $request, string $etag): bool
    {
        $ifNoneMatch = trim((string) $request->headers->get('If-None-Match', ''));

        if ($ifNoneMatch === '') {
            return false;
        }

        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $candidate = trim($candidate);
            // Weak validators compare equal for GET revalidation.
            if (str_starts_with($candidate, 'W/')) {
                $candidate = substr($candidate, 2);
            }

            if ($candidate === '*' || $candidate === $etag) {
                return true;
            }
        }

        return false;
    }
}
