<?php

namespace App\Support;

/**
 * Planar geometry for ROI / area validation. Coordinates are normalised to 0..1 (docs/02 table_rois).
 * Points are [x, y] pairs of int|float.
 */
final class Geometry
{
    public const EPS = 1e-9;

    /** Smallest accepted polygon area (normalised units): rejects slivers a user cannot even see. */
    public const MIN_AREA = 1e-4;

    /** True for a [x, y] pair of numbers in 0..1. */
    public static function isNormalizedPoint(mixed $p): bool
    {
        return is_array($p)
            && count($p) === 2
            && array_is_list($p)
            && is_numeric($p[0]) && is_numeric($p[1])
            && ! is_string($p[0]) && ! is_string($p[1])
            && $p[0] >= 0 && $p[0] <= 1 && $p[1] >= 0 && $p[1] <= 1
            && is_finite((float) $p[0]) && is_finite((float) $p[1]);
    }

    /**
     * Reason a polygon is unusable, or null when it is a valid simple polygon:
     * >= 3 points, all in 0..1, no repeated vertices, no self-intersection, non-trivial area.
     *
     * @return 'points'|'range'|'duplicate'|'self_intersection'|'area'|null
     */
    public static function polygonError(mixed $polygon): ?string
    {
        if (! is_array($polygon) || ! array_is_list($polygon) || count($polygon) < 3 || count($polygon) > 64) {
            return 'points';
        }
        foreach ($polygon as $p) {
            if (! self::isNormalizedPoint($p)) {
                return 'range';
            }
        }

        $pts = array_map(fn (array $p): array => [(float) $p[0], (float) $p[1]], $polygon);
        $n = count($pts);

        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                if (self::same($pts[$i], $pts[$j])) {
                    return 'duplicate';
                }
            }
        }

        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $adjacent = $j === $i + 1 || ($i === 0 && $j === $n - 1);
                if ($adjacent) {
                    // Neighbouring edges share a vertex; they must not fold back over each other.
                    if (self::foldsBack($pts, $i, $j, $n)) {
                        return 'self_intersection';
                    }

                    continue;
                }
                if (self::segmentsIntersect($pts[$i], $pts[($i + 1) % $n], $pts[$j], $pts[($j + 1) % $n])) {
                    return 'self_intersection';
                }
            }
        }

        return abs(self::signedArea($pts)) < self::MIN_AREA ? 'area' : null;
    }

    /** @param  list<array{0: float, 1: float}>  $pts */
    public static function signedArea(array $pts): float
    {
        $sum = 0.0;
        $n = count($pts);
        for ($i = 0; $i < $n; $i++) {
            [$x1, $y1] = $pts[$i];
            [$x2, $y2] = $pts[($i + 1) % $n];
            $sum += $x1 * $y2 - $x2 * $y1;
        }

        return $sum / 2;
    }

    /**
     * Order-insensitive polygon identity (same vertex cycle, either direction, any start).
     *
     * @param  array<int, array{0: float|int, 1: float|int}>  $a
     * @param  array<int, array{0: float|int, 1: float|int}>  $b
     */
    public static function samePolygon(array $a, array $b): bool
    {
        $a = self::round($a);
        $b = self::round($b);
        $n = count($a);
        if ($n !== count($b)) {
            return false;
        }
        foreach ([$b, array_reverse($b)] as $candidate) {
            for ($shift = 0; $shift < $n; $shift++) {
                $ok = true;
                for ($i = 0; $i < $n && $ok; $i++) {
                    $ok = $a[$i] === $candidate[($i + $shift) % $n];
                }
                if ($ok) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Canonical form for storage: floats rounded to 5 decimals (about 1 pixel on a 4K frame).
     *
     * @param  array<int, array{0: float|int, 1: float|int}>  $polygon
     * @return list<array{0: float, 1: float}>
     */
    public static function round(array $polygon): array
    {
        return array_map(fn (array $p): array => [round((float) $p[0], 5), round((float) $p[1], 5)], array_values($polygon));
    }

    /**
     * @param  array{0: float, 1: float}  $a
     * @param  array{0: float, 1: float}  $b
     */
    private static function same(array $a, array $b): bool
    {
        return abs($a[0] - $b[0]) < self::EPS && abs($a[1] - $b[1]) < self::EPS;
    }

    /** @param  list<array{0: float, 1: float}>  $pts */
    private static function foldsBack(array $pts, int $i, int $j, int $n): bool
    {
        // Edges (i,i+1) and (j,j+1) are adjacent; find the shared vertex and the two other endpoints.
        if ($j === $i + 1) {
            [$a, $shared, $b] = [$pts[$i], $pts[$j], $pts[($j + 1) % $n]];
        } else {
            [$a, $shared, $b] = [$pts[$j], $pts[$i], $pts[($i + 1) % $n]]; // wrap-around edge pair
        }
        $cross = ($shared[0] - $a[0]) * ($b[1] - $shared[1]) - ($shared[1] - $a[1]) * ($b[0] - $shared[0]);
        $dot = ($shared[0] - $a[0]) * ($b[0] - $shared[0]) + ($shared[1] - $a[1]) * ($b[1] - $shared[1]);

        return abs($cross) < self::EPS && $dot < 0; // collinear and turning 180 degrees
    }

    /**
     * Proper or touching intersection of segments p1p2 and p3p4 (including collinear overlap).
     *
     * @param  array{0: float, 1: float}  $p1
     * @param  array{0: float, 1: float}  $p2
     * @param  array{0: float, 1: float}  $p3
     * @param  array{0: float, 1: float}  $p4
     */
    public static function segmentsIntersect(array $p1, array $p2, array $p3, array $p4): bool
    {
        $d1 = self::orient($p3, $p4, $p1);
        $d2 = self::orient($p3, $p4, $p2);
        $d3 = self::orient($p1, $p2, $p3);
        $d4 = self::orient($p1, $p2, $p4);

        if ((($d1 > 0 && $d2 < 0) || ($d1 < 0 && $d2 > 0)) && (($d3 > 0 && $d4 < 0) || ($d3 < 0 && $d4 > 0))) {
            return true;
        }

        return ($d1 === 0 && self::onSegment($p3, $p4, $p1))
            || ($d2 === 0 && self::onSegment($p3, $p4, $p2))
            || ($d3 === 0 && self::onSegment($p1, $p2, $p3))
            || ($d4 === 0 && self::onSegment($p1, $p2, $p4));
    }

    /**
     * Sign of the cross product (-1, 0, 1) with an epsilon so near-collinear points count as collinear.
     *
     * @param  array{0: float, 1: float}  $a
     * @param  array{0: float, 1: float}  $b
     * @param  array{0: float, 1: float}  $c
     */
    private static function orient(array $a, array $b, array $c): int
    {
        $v = ($b[0] - $a[0]) * ($c[1] - $a[1]) - ($b[1] - $a[1]) * ($c[0] - $a[0]);

        return abs($v) < self::EPS ? 0 : ($v > 0 ? 1 : -1);
    }

    /**
     * @param  array{0: float, 1: float}  $a
     * @param  array{0: float, 1: float}  $b
     * @param  array{0: float, 1: float}  $p
     */
    private static function onSegment(array $a, array $b, array $p): bool
    {
        return $p[0] >= min($a[0], $b[0]) - self::EPS && $p[0] <= max($a[0], $b[0]) + self::EPS
            && $p[1] >= min($a[1], $b[1]) - self::EPS && $p[1] <= max($a[1], $b[1]) + self::EPS;
    }
}
