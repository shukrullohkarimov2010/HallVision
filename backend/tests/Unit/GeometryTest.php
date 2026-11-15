<?php

use App\Support\Geometry;

it('accepts simple polygons of any winding', function (array $poly) {
    expect(Geometry::polygonError($poly))->toBeNull();
})->with([
    'rectangle' => [[[0.1, 0.4], [0.3, 0.4], [0.3, 0.7], [0.1, 0.7]]],
    'rectangle, clockwise' => [[[0.1, 0.4], [0.1, 0.7], [0.3, 0.7], [0.3, 0.4]]],
    'triangle' => [[[0, 0], [1, 0], [0.5, 1]]],
    'concave L shape' => [[[0.1, 0.1], [0.5, 0.1], [0.5, 0.3], [0.3, 0.3], [0.3, 0.6], [0.1, 0.6]]],
    'integers on the border' => [[[0, 0], [1, 0], [1, 1], [0, 1]]],
]);

it('rejects too few or too many points', function (array $poly) {
    expect(Geometry::polygonError($poly))->toBe('points');
})->with([
    'empty' => [[]],
    'two points' => [[[0.1, 0.1], [0.5, 0.5]]],
    'not a list' => [['a' => [0.1, 0.1], 'b' => [0.2, 0.1], 'c' => [0.2, 0.2]]],
    '65 points' => [array_map(fn ($i) => [0.5 + 0.4 * cos($i / 65 * 2 * M_PI), 0.5 + 0.4 * sin($i / 65 * 2 * M_PI)], range(0, 64))],
]);

it('rejects coordinates outside 0..1 and malformed points', function (array $poly) {
    expect(Geometry::polygonError($poly))->toBe('range');
})->with([
    'x above 1' => [[[0.1, 0.1], [1.01, 0.1], [0.5, 0.5]]],
    'negative y' => [[[0.1, -0.01], [0.5, 0.1], [0.5, 0.5]]],
    'three coordinates' => [[[0.1, 0.1, 0.1], [0.5, 0.1], [0.5, 0.5]]],
    'string coordinate' => [[['a', 0.1], [0.5, 0.1], [0.5, 0.5]]],
    'null point' => [[[0.1, 0.1], null, [0.5, 0.5]]],
    'pixel coordinates' => [[[120, 400], [300, 400], [300, 700]]],
]);

it('rejects repeated vertices', function () {
    expect(Geometry::polygonError([[0.1, 0.1], [0.5, 0.1], [0.5, 0.5], [0.5, 0.1]]))->toBe('duplicate');
});

it('rejects self-intersecting polygons', function (array $poly) {
    expect(Geometry::polygonError($poly))->toBe('self_intersection');
})->with([
    'bow tie' => [[[0.1, 0.1], [0.5, 0.5], [0.5, 0.1], [0.1, 0.5]]],
    'figure eight with 6 points' => [[[0.1, 0.1], [0.4, 0.1], [0.1, 0.4], [0.4, 0.4], [0.7, 0.4], [0.7, 0.1]]],
    'edge touches another edge' => [[[0.1, 0.1], [0.6, 0.1], [0.6, 0.6], [0.3, 0.1], [0.1, 0.6]]],
    'folds back on itself' => [[[0.1, 0.1], [0.5, 0.1], [0.3, 0.1], [0.3, 0.5]]],
]);

it('rejects degenerate (zero-area) polygons', function () {
    expect(Geometry::polygonError([[0.1, 0.1], [0.5, 0.5], [0.9, 0.9]]))->toBeIn(['area', 'self_intersection']);
    expect(Geometry::polygonError([[0.1, 0.1], [0.1005, 0.1], [0.1, 0.1005]]))->toBe('area');
});

it('tells identical polygons regardless of start vertex and direction', function () {
    $a = [[0.1, 0.1], [0.5, 0.1], [0.5, 0.5], [0.1, 0.5]];

    expect(Geometry::samePolygon($a, [[0.5, 0.5], [0.1, 0.5], [0.1, 0.1], [0.5, 0.1]]))->toBeTrue()
        ->and(Geometry::samePolygon($a, array_reverse($a)))->toBeTrue()
        ->and(Geometry::samePolygon($a, [[0.1, 0.1], [0.5, 0.1], [0.5, 0.5], [0.1, 0.6]]))->toBeFalse()
        ->and(Geometry::samePolygon($a, [[0.1, 0.1], [0.5, 0.1], [0.5, 0.5]]))->toBeFalse();
});

it('detects segment intersections including touching and collinear overlap', function () {
    expect(Geometry::segmentsIntersect([0, 0], [1, 1], [0, 1], [1, 0]))->toBeTrue()
        ->and(Geometry::segmentsIntersect([0, 0], [1, 0], [0.5, 0], [2, 0]))->toBeTrue()   // collinear overlap
        ->and(Geometry::segmentsIntersect([0, 0], [1, 0], [1, 0], [1, 1]))->toBeTrue()      // touch at an end
        ->and(Geometry::segmentsIntersect([0, 0], [1, 0], [0, 0.1], [1, 0.1]))->toBeFalse() // parallel
        ->and(Geometry::segmentsIntersect([0, 0], [0.4, 0], [0.5, 0], [1, 0]))->toBeFalse(); // collinear, apart
});

it('rounds coordinates to 5 decimals', function () {
    expect(Geometry::round([[0.123456789, 1], [0, 0.5]]))->toBe([[0.12346, 1.0], [0.0, 0.5]]);
});
