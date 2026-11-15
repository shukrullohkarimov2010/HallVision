<?php

namespace App\Http\Controllers\Api\V1;

use App\Exports\TabularExport;
use App\Http\Controllers\Controller;
use App\Services\Analytics\AnalyticsExporter;
use App\Services\Analytics\AnalyticsQuery;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

/** GET /analytics/export?type=&format=csv|xlsx&from&to (docs/03 section 8), synchronous, up to 100 000 rows. */
class AnalyticsExportController extends Controller
{
    public function __invoke(Request $request, AnalyticsExporter $exporter): Response
    {
        $q = AnalyticsQuery::fromRequest($request, 'analytics.view');
        $data = $request->validate([
            'type' => ['required', 'in:'.implode(',', AnalyticsExporter::TYPES)],
            'format' => ['required', 'in:csv,xlsx'],
        ]);
        [$headings, $rows] = $exporter->build($data['type'], $q);
        $name = sprintf('hallvision-%s-%d-%s_%s.%s', $data['type'], $q->venue->id, $q->fromDateString(), $q->toDateString(), $data['format']);

        if ($data['format'] === 'xlsx') {
            $content = Excel::raw(new TabularExport($headings, $rows), ExcelWriter::XLSX);

            return response($content, 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="'.$name.'"',
            ]);
        }

        return response()->streamDownload(function () use ($headings, $rows): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so that Excel opens Cyrillic correctly
            fputcsv($out, $headings, ',', '"', '\\');
            foreach ($rows() as $row) {
                fputcsv($out, array_map([self::class, 'cell'], $row), ',', '"', '\\');
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Neutralizes spreadsheet formulas in user-controlled text (CSV injection). */
    public static function cell(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && str_contains("=+-@\t\r", $value[0])) {
            return "'".$value;
        }

        return $value;
    }
}
