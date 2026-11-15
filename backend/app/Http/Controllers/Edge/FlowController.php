<?php

namespace App\Http\Controllers\Edge;

use App\Http\Controllers\Controller;
use App\Models\EdgeDevice;
use App\Services\Analytics\FlowIngest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FlowController extends Controller
{
    public const MAX_ITEMS = 500;

    public function __construct(private readonly FlowIngest $ingest) {}

    /**
     * POST /flow: one-minute buckets of people counts, upsert by (camera_id, area_id, bucket_start).
     * Re-sending a bucket overwrites it (values are never summed), so retries are safe (docs/02 section 5).
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate(['items' => ['required', 'array', 'min:1', 'max:'.self::MAX_ITEMS]]);
        /** @var EdgeDevice $device */
        $device = $request->user('edge');
        /** @var list<mixed> $items */
        $items = array_values($request->input('items'));

        return response()->json(['data' => $this->ingest->ingest($device, $items)]);
    }
}
