<?php

namespace App\Http\Controllers\Edge;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessObservationsBatch;
use App\Models\Camera;
use App\Models\EdgeDevice;
use App\Models\Table;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class ObservationController extends Controller
{
    public const MAX_ITEMS = 200;

    /** An observation may not be from the future by more than this (clock skew tolerance), nor older than 72 h. */
    public const FUTURE_TOLERANCE_SECONDS = 60;

    public const MAX_AGE_HOURS = 72;

    /**
     * Fast path of the per-item rules below for the shape the edge agent always sends (strictly typed JSON): returns true
     * only when the full Validator would also pass, anything unusual (numeric strings, "1"/"0" booleans, odd dates)
     * returns false and goes through the Validator as before. Building a Validator per item costs ~0.4 ms, i.e. ~9 ms
     * per 20-item batch, more than the database work of the whole request.
     *
     * @param  array<array-key, mixed>  $item
     */
    public static function passesFastValidation(array $item): bool
    {
        $uuid = $item['uuid'] ?? null;
        $occurredAt = $item['occurred_at'] ?? null;
        $people = $item['people_count'] ?? null;
        $staff = $item['staff_count'] ?? null;
        $confidence = $item['confidence'] ?? null;
        $tableware = $item['tableware'] ?? null;
        $occluded = $item['occluded'] ?? null;

        if (! is_string($uuid) || ! Str::isUuid($uuid)
            || ! is_int($item['camera_id'] ?? null) || ! is_int($item['table_id'] ?? null)
            || ! is_int($people) || $people < 0 || $people > 30
            || ! is_int($staff) || $staff < 0
            || (! is_float($confidence) && ! is_int($confidence)) || $confidence < 0 || $confidence > 1
            || ($tableware !== null && ! is_bool($tableware))
            || ($occluded !== null && ! is_bool($occluded))
            || ! is_string($occurredAt)) {
            return false;
        }

        // the `date` rule: strtotime() must understand the value and the parsed day must exist
        if (strtotime($occurredAt) === false) {
            return false;
        }
        $parsed = date_parse($occurredAt);

        return checkdate((int) $parsed['month'], (int) $parsed['day'], (int) $parsed['year']);
    }

    /**
     * POST /observations: validates cheaply, answers at once, processing is asynchronous (docs/03 section 10).
     * Bad items are reported one by one; the rest of the batch is still accepted.
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate(['items' => ['required', 'array', 'min:1', 'max:'.self::MAX_ITEMS]]);
        /** @var EdgeDevice $device */
        $device = $request->user('edge');
        /** @var list<mixed> $items */
        $items = array_values($request->input('items'));

        $now = CarbonImmutable::now();
        $rules = [
            'uuid' => ['required', 'uuid'],
            'camera_id' => ['required', 'integer'],
            'table_id' => ['required', 'integer'],
            'occurred_at' => ['required', 'date'],
            'people_count' => ['required', 'integer', 'between:0,30'],
            'staff_count' => ['required', 'integer', 'min:0'],
            'tableware' => ['nullable', 'boolean'],
            'confidence' => ['required', 'numeric', 'between:0,1'],
            'occluded' => ['nullable', 'boolean'],
        ];

        $tableIds = collect($items)->map(fn ($i) => is_array($i) ? ($i['table_id'] ?? null) : null)->filter(fn ($v) => is_int($v) || ctype_digit((string) $v))->unique()->values();
        $tables = Table::query()->where('venue_id', $device->venue_id)->whereIn('id', $tableIds)->get(['id', 'is_active', 'fsm_state'])->keyBy('id');
        $cameraIds = Camera::query()->where('edge_device_id', $device->id)->pluck('id')->flip();

        // uuids already processed per table (the last TableFsmState::RECENT_UUIDS live in fsm_state, no cache needed)
        $known = $tables->map(fn (Table $t) => array_flip((array) ($t->fsm_state['recent_uuids'] ?? [])));

        $accepted = [];
        $seen = [];
        $duplicates = 0;
        $rejected = [];

        foreach ($items as $n => $item) {
            $uuid = is_array($item) && is_string($item['uuid'] ?? null) ? $item['uuid'] : null;
            $reject = function (string $reason) use (&$rejected, $uuid): void {
                $rejected[] = ['uuid' => $uuid, 'reason' => $reason];
            };

            if (! is_array($item) || (! self::passesFastValidation($item) && Validator::make($item, $rules)->fails())) {
                $reject('invalid_payload');

                continue;
            }
            $occurredAt = CarbonImmutable::parse($item['occurred_at'])->utc();
            if ((int) $item['staff_count'] > (int) $item['people_count']
                || $occurredAt->gt($now->addSeconds(self::FUTURE_TOLERANCE_SECONDS))
                || $occurredAt->lt($now->subHours(self::MAX_AGE_HOURS))
                || ! $cameraIds->has((int) $item['camera_id'])) {
                $reject('invalid_payload');

                continue;
            }

            $table = $tables->get((int) $item['table_id']);
            if ($table === null) {
                $reject('unknown_table');

                continue;
            }
            if (! $table->is_active) {
                $reject('inactive_table');

                continue;
            }

            if (isset($seen[$uuid]) || isset($known[$table->id][$uuid])) {
                $duplicates++;

                continue;
            }
            $seen[$uuid] = true;

            $accepted[] = [
                'uuid' => $uuid,
                'camera_id' => (int) $item['camera_id'],
                'table_id' => (int) $item['table_id'],
                'occurred_at' => $occurredAt->format('Y-m-d\TH:i:s.v\Z'),
                'people_count' => (int) $item['people_count'],
                'staff_count' => (int) $item['staff_count'],
                'tableware' => array_key_exists('tableware', $item) && $item['tableware'] !== null ? filter_var($item['tableware'], FILTER_VALIDATE_BOOLEAN) : null,
                'confidence' => (float) $item['confidence'],
                'occluded' => filter_var($item['occluded'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ];
        }

        if ($accepted !== []) {
            ProcessObservationsBatch::dispatch($accepted);
        }

        return response()->json(['data' => [
            'accepted' => count($accepted),
            'duplicates' => $duplicates,
            'rejected' => $rejected,
        ]]);
    }
}
