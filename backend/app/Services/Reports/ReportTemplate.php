<?php

namespace App\Services\Reports;

/**
 * Deterministic AI report without an LLM (docs/06 section 7): the PHP twin of `ai-service/app/reports.py`
 * (`template_report`), used when the ai-service is not configured or does not answer. Texts are in
 * `lang/{ru,tg,en}/ai_reports.php`; it formats only numbers that are in the payload.
 *
 * @phpstan-type Structured array{highlights: list<string>, problems: list<string>, recommendations: list<string>}
 */
final class ReportTemplate
{
    public const MAX_TEXT_CHARS = 1200;

    public const BUSY_OCCUPANCY_PCT = 80.0;

    public const QUIET_OCCUPANCY_PCT = 30.0;

    /**
     * @param  array<string, mixed>  $p  the payload of `POST /reports/generate`
     * @return array{text: string, structured: Structured}
     */
    public function render(array $p): array
    {
        $text = '';
        $structured = ['highlights' => [], 'problems' => [], 'recommendations' => []];
        foreach ([3, 2, 1, 0] as $topN) {
            $structured = $this->build($p, $topN);
            $text = $this->text($p, $structured);
            if (mb_strlen($text) <= self::MAX_TEXT_CHARS) {
                break;
            }
        }

        return ['text' => self::clip($text), 'structured' => $structured];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return Structured
     */
    private function build(array $p, int $topN): array
    {
        $lang = $this->lang($p);
        $t = fn (string $key, array $replace = []): string => __("ai_reports.{$key}", $replace, $lang);
        $n = fn (float|int $v): string => self::num($v, $lang);
        /** @var array<string, mixed> $m */
        $m = (array) ($p['metrics'] ?? []);
        /** @var array<string, mixed> $c */
        $c = (array) ($p['comparison'] ?? []);
        $cmp = function (string $key) use ($c, $t, $n): string {
            $pct = $c[$key] ?? null;
            if (! is_numeric($pct)) {
                return '';
            }
            $pct = (float) $pct;

            return $t('vs_prev', ['p' => ($pct >= 0 ? '+' : '-').$n(abs($pct))]);
        };

        $highlights = [];
        if (isset($m['occupancy_pct'])) {
            $highlights[] = $t('occupancy', ['v' => $n($m['occupancy_pct']), 'cmp' => $cmp('occupancy_change_pct')]);
        }
        if (isset($m['guests_in'])) {
            $highlights[] = $t('guests_in', ['v' => (string) $m['guests_in'], 'cmp' => $cmp('guests_in_change_pct')]);
        } elseif (isset($m['sessions_closed'])) {
            $highlights[] = $t('sessions', ['v' => (string) $m['sessions_closed']]);
        }
        if (isset($m['wait_avg_min'], $m['wait_p90_min'])) {
            $highlights[] = $t('wait', ['a' => $n($m['wait_avg_min']), 'b' => $n($m['wait_p90_min']), 'cmp' => $cmp('wait_avg_change_pct')]);
        } elseif (isset($m['wait_avg_min'])) {
            $highlights[] = $t('wait_avg_only', ['a' => $n($m['wait_avg_min']), 'cmp' => $cmp('wait_avg_change_pct')]);
        }
        if ($highlights === []) {
            $highlights[] = $t('no_data');
        }

        $exceeded = (int) ($m['wait_exceeded_count'] ?? 0);
        $problems = [];
        if ($exceeded > 0) {
            $problems[] = $t('exceeded', ['n' => (string) $exceeded, 'cmp' => $cmp('wait_exceeded_change_pct')]);
        }
        $hours = array_values(array_filter((array) ($p['problem_hours'] ?? []), fn ($h) => (int) $h['wait_exceeded_count'] > 0));
        usort($hours, fn ($a, $b) => [-$a['wait_exceeded_count'], $a['hour']] <=> [-$b['wait_exceeded_count'], $b['hour']]);
        $hours = array_slice($hours, 0, $topN);
        if ($hours !== []) {
            $items = implode(', ', array_map(fn ($h) => $h['hour'].':00 ('.$h['wait_exceeded_count'].')', $hours));
            $problems[] = $t('peak_hours', ['items' => $items]);
        }
        $tables = array_values((array) ($p['problem_tables'] ?? []));
        usort($tables, fn ($a, $b) => [-$a['wait_max_min'], (string) $a['number']] <=> [-$b['wait_max_min'], (string) $b['number']]);
        $tables = array_slice($tables, 0, $topN);
        if ($tables !== []) {
            $items = implode(', ', array_map(fn ($x) => $t('table_item', ['n' => (string) $x['number'], 'v' => $n($x['wait_max_min'])]), $tables));
            $problems[] = $t('tables', ['items' => $items]);
        }
        $anomalies = array_values((array) ($p['anomalies'] ?? []));
        usort($anomalies, fn ($a, $b) => [-abs($a['z']), (string) $a['label']] <=> [-abs($b['z']), (string) $b['label']]);
        $anomalies = array_slice($anomalies, 0, $topN);
        foreach ($anomalies as $a) {
            $problems[] = $t('anomaly', ['metric' => $t($a['metric'] === 'occupancy' ? 'metric_occupancy' : 'metric_wait'), 'label' => (string) $a['label'], 'z' => $n($a['z'])]);
        }
        if ($problems === []) {
            $problems[] = $t('no_problems');
        }

        $candidates = [];
        if ($exceeded > 0 || $hours !== []) {
            $candidates[] = $t('rec_staff');
        }
        if ($tables !== []) {
            $candidates[] = $t('rec_tables');
        }
        if ($anomalies !== []) {
            $candidates[] = $t('rec_anomalies');
        }
        $occupancy = isset($m['occupancy_pct']) ? (float) $m['occupancy_pct'] : null;
        if ($occupancy !== null && $occupancy >= self::BUSY_OCCUPANCY_PCT) {
            $candidates[] = $t('rec_busy');
        } elseif ($occupancy !== null && $occupancy < self::QUIET_OCCUPANCY_PCT) {
            $candidates[] = $t('rec_quiet');
        }
        array_push($candidates, $t('rec_threshold'), $t('rec_team'), $t('rec_next'));

        return ['highlights' => $highlights, 'problems' => $problems, 'recommendations' => array_slice($candidates, 0, 3)];
    }

    /**
     * @param  array<string, mixed>  $p
     * @param  Structured  $s
     */
    private function text(array $p, array $s): string
    {
        $lang = $this->lang($p);
        $start = (string) $p['period_start'];
        $end = (string) $p['period_end'];
        $title = ($p['period_type'] ?? 'daily') === 'daily'
            ? __('ai_reports.title_daily', ['start' => $start], $lang)
            : __('ai_reports.title_weekly', ['start' => $start, 'end' => $end], $lang);

        $lines = [$title, ''];
        foreach ([['h_highlights', $s['highlights']], ['h_problems', $s['problems']], ['h_recommendations', $s['recommendations']]] as [$header, $items]) {
            $lines[] = __("ai_reports.{$header}", [], $lang).':';
            foreach ($items as $item) {
                $lines[] = '- '.$item;
            }
            $lines[] = '';
        }

        return trim(implode("\n", $lines));
    }

    /** At most one decimal, a trailing zero dropped, decimal comma for ru/tg. */
    public static function num(float|int|string $value, string $lang): string
    {
        $s = number_format((float) $value, 1, '.', '');
        if (str_ends_with($s, '.0')) {
            $s = substr($s, 0, -2);
        }
        if ($s === '-0') {
            $s = '0';
        }

        return in_array($lang, ['ru', 'tg'], true) ? str_replace('.', ',', $s) : $s;
    }

    public static function clip(string $text, int $limit = self::MAX_TEXT_CHARS): string
    {
        return mb_strlen($text) <= $limit ? $text : rtrim(mb_substr($text, 0, $limit - 1)).'…';
    }

    /** @param  array<string, mixed>  $p */
    private function lang(array $p): string
    {
        $lang = (string) ($p['language'] ?? 'ru');

        return in_array($lang, ['ru', 'tg', 'en'], true) ? $lang : 'ru';
    }
}
