<?php

namespace App\Services\Forecast;

/**
 * Release forecast of the tables of one venue (docs/06 section 6). Plain data, so it can sit in the cache.
 *
 * @phpstan-type TableRow array{table_id: int, status: string, remaining_seconds: int|null, predicted_free_at: string|null, method: string, soon_free: bool, cohort_size: int}
 */
final class VenueForecast
{
    /**
     * @param  array<int, TableRow>  $tables  by table id
     * @param  array{table_id: int, predicted_free_at: string}|null  $nextFree
     */
    public function __construct(
        public readonly array $tables = [],
        public readonly ?array $nextFree = null,
        /** ai-service or php (the fallback). */
        public readonly string $source = 'none',
    ) {}

    public static function empty(): self
    {
        return new self;
    }

    public function soonFree(int $tableId): bool
    {
        return (bool) ($this->tables[$tableId]['soon_free'] ?? false);
    }

    /** The predicted release of an occupied or cleaning table; null for free/unknown/reserved ones. */
    public function predictedFreeAt(int $tableId): ?string
    {
        $row = $this->tables[$tableId] ?? null;

        return $row !== null && $row['status'] !== 'free' ? $row['predicted_free_at'] : null;
    }

    public function soonFreeCount(): int
    {
        return count(array_filter($this->tables, fn (array $t) => $t['soon_free']));
    }

    /**
     * Fields TableResource adds to a table. A forecast made for another status than the live one (the table changed
     * within the 30 s of the cache) is not applied.
     *
     * @return array{soon_free: bool, predicted_free_at: string|null}
     */
    public function overlay(int $tableId, ?string $liveStatus = null): array
    {
        if ($liveStatus !== null && ($this->tables[$tableId]['status'] ?? null) !== $liveStatus) {
            return ['soon_free' => false, 'predicted_free_at' => null];
        }

        return ['soon_free' => $this->soonFree($tableId), 'predicted_free_at' => $this->predictedFreeAt($tableId)];
    }
}
