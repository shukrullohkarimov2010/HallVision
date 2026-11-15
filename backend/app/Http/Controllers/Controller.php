<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

abstract class Controller
{
    /** Default page size 25, max 100 (docs/03-api.md section 1). */
    protected function perPage(Request $request): int
    {
        return min(max((int) $request->query('per_page', 25), 1), 100);
    }

    /**
     * Paginated list in the documented envelope: {"data": [...], "meta": {page, per_page, total, last_page}}.
     *
     * @template TKey of array-key
     * @template TValue
     *
     * @param  LengthAwarePaginator<TKey, TValue>  $paginator
     * @param  callable(mixed): mixed  $transform
     */
    protected function paginated(LengthAwarePaginator $paginator, callable $transform): JsonResponse
    {
        return response()->json([
            'data' => collect($paginator->items())->map($transform)->values(),
            'meta' => [
                'page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }
}
