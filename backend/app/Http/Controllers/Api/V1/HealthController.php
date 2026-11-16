<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

class HealthController extends Controller
{
    /**
     * Liveness/readiness probe. Queues, cache and rate limits live in the same MySQL database (no Redis), so the
     * database is the only dependency to check.
     */
    public function __invoke(): JsonResponse
    {
        $db = $this->probe(fn () => DB::select('select 1'));

        return response()->json(
            ['data' => ['status' => $db ? 'ok' : 'degraded', 'db' => $db]],
            $db ? 200 : 503,
        );
    }

    private function probe(callable $check): bool
    {
        try {
            $check();

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
