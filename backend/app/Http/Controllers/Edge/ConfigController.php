<?php

namespace App\Http\Controllers\Edge;

use App\Http\Controllers\Controller;
use App\Models\EdgeDevice;
use App\Services\Edge\ConfigBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ConfigController extends Controller
{
    public function __construct(private readonly ConfigBuilder $builder) {}

    /**
     * GET /config. ETag is the config_version; a matching If-None-Match answers 304 without building the document.
     */
    public function __invoke(Request $request): JsonResponse|Response
    {
        /** @var EdgeDevice $device */
        $device = $request->user('edge');
        $etag = '"'.$device->config_version.'"';
        $headers = ['ETag' => $etag, 'Cache-Control' => 'no-store, private'];

        if ($this->matches($request->header('If-None-Match'), $device->config_version)) {
            return response('', 304, $headers);
        }

        return response()->json(['data' => $this->builder->build($device)], 200, $headers);
    }

    /** Accepts `"7"`, `7`, `W/"7"` and lists like `"6", "7"`; `*` always matches. */
    private function matches(?string $header, int $version): bool
    {
        if ($header === null || trim($header) === '') {
            return false;
        }

        foreach (explode(',', $header) as $candidate) {
            $candidate = trim(preg_replace('#^W/#', '', trim($candidate)) ?? '', " \"'");
            if ($candidate === '*' || $candidate === (string) $version) {
                return true;
            }
        }

        return false;
    }
}
