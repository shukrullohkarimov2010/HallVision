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
     * Liveness/readiness probe: checks the database and, when cache/queue/session use it, Redis.
     * Without Redis in use `redis` is null and does not affect the status (local dev without Redis).
     */
    public function __invoke(): JsonResponse
    {
        $db = $this->probe(fn () => DB::select('select 1'));
        $redis = $this->usesRedis() ? $this->probe(fn () => Redis::connection()->ping()) : null;
        $ok = $db && $redis !== false;

        return response()->json(
            ['data' => ['status' => $ok ? 'ok' : 'degraded', 'db' => $db, 'redis' => $redis]],
            $ok ? 200 : 503,
        );
    }

    private function usesRedis(): bool
    {
        return config('cache.default') === 'redis'
            || config('queue.default') === 'redis'
            || config('session.driver') === 'redis';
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
