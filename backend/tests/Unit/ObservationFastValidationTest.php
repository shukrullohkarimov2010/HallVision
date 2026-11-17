<?php

use App\Http\Controllers\Edge\ObservationController;
use Illuminate\Support\Facades\Validator;

/*
| The ingest fast path may only say "valid" when the full Validator (the rules of ObservationController::store) would
| say the same; for every other shape it must hand over to the Validator. Checked on valid and on broken items.
*/

function observationRules(): array
{
    return [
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
}

function observationItem(array $override = [], array $drop = []): array
{
    $item = array_merge([
        'uuid' => '3f2b8c1e-5d4a-4e8b-9c7d-1a2b3c4d5e6f', 'camera_id' => 1, 'table_id' => 2, 'occurred_at' => '2026-11-17T10:00:00.250Z',
        'people_count' => 3, 'staff_count' => 1, 'tableware' => true, 'confidence' => 0.9, 'occluded' => false,
    ], $override);
    foreach ($drop as $key) {
        unset($item[$key]);
    }

    return $item;
}

it('accepts what the Validator accepts for a well-typed item', function (array $item) {
    expect(ObservationController::passesFastValidation($item))->toBeTrue();
    expect(Validator::make($item, observationRules())->fails())->toBeFalse();
})->with([
    'plain' => [fn () => observationItem()],
    'nulls for the optional fields' => [fn () => observationItem(['tableware' => null, 'occluded' => null])],
    'optional fields absent' => [fn () => observationItem([], ['tableware', 'occluded'])],
    'zero counts and confidence 0' => [fn () => observationItem(['people_count' => 0, 'staff_count' => 0, 'confidence' => 0])],
    'confidence 1 and 30 people' => [fn () => observationItem(['people_count' => 30, 'confidence' => 1.0])],
    'offset instead of Z' => [fn () => observationItem(['occurred_at' => '2026-11-17T15:00:00+05:00'])],
]);

it('never accepts an item the Validator rejects', function (array $item) {
    $fast = ObservationController::passesFastValidation($item);
    $valid = ! Validator::make($item, observationRules())->fails();

    expect($fast && ! $valid)->toBeFalse();
})->with([
    'bad uuid' => [fn () => observationItem(['uuid' => 'not-a-uuid'])],
    'uuid missing' => [fn () => observationItem([], ['uuid'])],
    'people above 30' => [fn () => observationItem(['people_count' => 31])],
    'negative people' => [fn () => observationItem(['people_count' => -1])],
    'negative staff' => [fn () => observationItem(['staff_count' => -1])],
    'fractional people' => [fn () => observationItem(['people_count' => 1.5])],
    'confidence above 1' => [fn () => observationItem(['confidence' => 1.01])],
    'negative confidence' => [fn () => observationItem(['confidence' => -0.1])],
    'confidence missing' => [fn () => observationItem([], ['confidence'])],
    'camera id string' => [fn () => observationItem(['camera_id' => 'abc'])],
    'table id null' => [fn () => observationItem(['table_id' => null])],
    'tableware not boolean' => [fn () => observationItem(['tableware' => 'maybe'])],
    'occluded array' => [fn () => observationItem(['occluded' => []])],
    'date garbage' => [fn () => observationItem(['occurred_at' => 'yesterday-ish?'])],
    'date missing' => [fn () => observationItem([], ['occurred_at'])],
    'impossible day' => [fn () => observationItem(['occurred_at' => '2026-02-30T10:00:00Z'])],
    'date as number' => [fn () => observationItem(['occurred_at' => 12345])],
]);

it('leaves lenient shapes to the Validator', function (array $item) {
    // valid for the Validator, but not strictly typed: the fast path must decline instead of guessing
    expect(Validator::make($item, observationRules())->fails())->toBeFalse();
    expect(ObservationController::passesFastValidation($item))->toBeFalse();
})->with([
    'numeric strings' => [fn () => observationItem(['people_count' => '3', 'staff_count' => '0', 'camera_id' => '1'])],
    'string booleans' => [fn () => observationItem(['tableware' => '1', 'occluded' => '0'])],
    'integer booleans' => [fn () => observationItem(['tableware' => 1, 'occluded' => 0])],
    'confidence as string' => [fn () => observationItem(['confidence' => '0.5'])],
]);
