<?php

namespace App\Http\Support;

use App\Shared\Domain\Pagination\PaginatedResult;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Presentation-layer bridge (BE-001): converts the framework-free
 * Domain PaginatedResult back into a Laravel LengthAwarePaginator so
 * Resource::collection(...) keeps emitting the identical
 * data/links/meta response shape as before.
 */
final class PaginatorAdapter
{
    /**
     * @template T
     *
     * @param  PaginatedResult<T>  $result
     * @return LengthAwarePaginator<int, T>
     */
    public static function toLengthAwarePaginator(PaginatedResult $result, ?Request $request = null): LengthAwarePaginator
    {
        return new LengthAwarePaginator(
            items: $result->items(),
            total: $result->total(),
            perPage: $result->perPage(),
            currentPage: $result->currentPage(),
            options: [
                'path' => $request?->url() ?? LengthAwarePaginator::resolveCurrentPath(),
                'pageName' => 'page',
            ],
        );
    }
}
