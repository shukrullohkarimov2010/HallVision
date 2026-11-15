<?php

namespace App\Exports;

use Closure;
use Generator;
use Maatwebsite\Excel\Concerns\FromGenerator;
use Maatwebsite\Excel\Concerns\WithHeadings;

/** A header row plus rows produced lazily by a callback (xlsx export of /analytics/export). */
final class TabularExport implements FromGenerator, WithHeadings
{
    /**
     * @param  list<string>  $headings
     * @param  Closure(): iterable<list<scalar|null>>  $rows
     */
    public function __construct(private readonly array $headings, private readonly Closure $rows) {}

    /** @return list<string> */
    public function headings(): array
    {
        return $this->headings;
    }

    public function generator(): Generator
    {
        yield from ($this->rows)();
    }
}
