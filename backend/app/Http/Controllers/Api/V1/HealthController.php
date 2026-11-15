<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

class HealthController extends Controller
{
    /**
     * Liveness/readiness probe: checks the database and Redis connections.
     */
    public function __invoke(): JsonResponse
    {
        $db = $this->probe(fn () => DB::select('select 1'));
        $redis = $this->probe(fn () => Redis::connection()->ping());

        return response()->json(
            ['data' => ['status' => $db && $redis ? 'ok' : 'degraded', 'db' => $db, 'redis' => $redis]],
            $db && $redis ? 200 : 503,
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
