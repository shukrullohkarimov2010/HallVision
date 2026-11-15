<?php

namespace App\Support;

/** Small statistics helpers shared by analytics (percentiles match MySQL-less `percentile_cont`). */
final class Stats
{
    /**
     * Linear-interpolated percentile (PostgreSQL percentile_cont): p in 0..1; null for an empty list.
     *
     * @param  list<int|float>  $values
     */
    public static function percentile(array $values, float $p): ?float
    {
        if ($values === []) {
            return null;
        }
        sort($values);
        $n = count($values);
        $pos = $p * ($n - 1);
        $lo = (int) floor($pos);
        $hi = (int) ceil($pos);

        return $values[$lo] + ($values[$hi] - $values[$lo]) * ($pos - $lo);
    }

    /** @param  list<int|float>  $values */
    public static function median(array $values): ?float
    {
        return self::percentile($values, 0.5);
    }

    /** @param  list<int|float>  $values */
    public static function mean(array $values): ?float
    {
        return $values === [] ? null : array_sum($values) / count($values);
    }
}
