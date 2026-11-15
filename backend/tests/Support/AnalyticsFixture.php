<?php

namespace Tests\Support;

use App\Models\Organization;
use App\Models\Plan;
use App\Models\Table;
use App\Models\TableSession;
use App\Models\Venue;
use App\Support\Tenant;
use App\Support\VenueDefaults;
use Carbon\CarbonImmutable;
use Database\Seeders\PlanSeeder;

/**
 * Reference data of docs/08 section 5: 10 active tables, TZ Asia/Almaty (UTC+5), wait threshold 300 s, five sessions
 * on 2026-11-15 (local), every one followed by 5 minutes of cleaning (`closed_at = left_at + 5 min`).
 *
 * | S | table | seated | left  | wait | exceeded |
 * | 1 | T01   | 12:40  | 13:40 | 120  | no       |
 * | 2 | T02   | 13:00  | 14:00 | 330  | yes      |
 * | 3 | T03   | 13:10  | 13:50 | 60   | no       |
 * | 4 | T04   | 13:20  | 14:20 | 480  | yes      |
 * | 5 | T05   | 13:30  | 13:45 | 30   | no       |
 */
final class AnalyticsFixture
{
    public const DATE = '2026-11-15';

    /** @var list<array{0: string, 1: string, 2: string, 3: int, 4: bool}> table, seated, left (local H:i), wait, exceeded */
    public const SESSIONS = [
        ['T01', '12:40', '13:40', 120, false],
        ['T02', '13:00', '14:00', 330, true],
        ['T03', '13:10', '13:50', 60, false],
        ['T04', '13:20', '14:20', 480, true],
        ['T05', '13:30', '13:45', 30, false],
    ];

    /** @return array{org: Organization, venue: Venue, tables: array<string, Table>, sessions: list<TableSession>} */
    public static function build(string $plan = 'pro'): array
    {
        (new PlanSeeder)->run();
        $org = Organization::factory()->create(['status' => 'active', 'plan_id' => Plan::where('code', $plan)->value('id')]);
        $venue = Tenant::withoutScope(fn () => Venue::factory()->create([
            'organization_id' => $org->id, 'timezone' => 'Asia/Almaty', 'settings' => VenueDefaults::settings(), 'privacy' => VenueDefaults::privacy(),
        ]));

        $tables = [];
        foreach (range(1, 10) as $n) {
            $number = sprintf('T%02d', $n);
            $tables[$number] = Tenant::withoutScope(fn () => Table::factory()->create([
                'venue_id' => $venue->id, 'organization_id' => $org->id, 'number' => $number, 'status' => 'free', 'status_since' => now(),
            ]));
        }

        $sessions = [];
        foreach (self::SESSIONS as [$number, $seated, $left, $wait, $exceeded]) {
            $sessions[] = self::session($venue, $tables[$number], self::local($seated), self::local($left), $wait, $exceeded);
        }

        return ['org' => $org, 'venue' => $venue, 'tables' => $tables, 'sessions' => $sessions];
    }

    /** A session closed 5 minutes after the guests left; `seated`/`left` are UTC instants. */
    public static function session(Venue $venue, Table $table, CarbonImmutable $seated, CarbonImmutable $left, ?int $wait, bool $exceeded = false, array $extra = []): TableSession
    {
        return Tenant::withoutScope(fn () => TableSession::create($extra + [
            'organization_id' => $venue->organization_id, 'venue_id' => $venue->id, 'table_id' => $table->id,
            'seated_at' => $seated, 'first_service_at' => $wait !== null ? $seated->addSeconds($wait) : null,
            'left_at' => $left, 'cleaning_started_at' => $left, 'cleaned_at' => $left->addMinutes(5), 'closed_at' => $left->addMinutes(5),
            'guests_peak' => 2, 'wait_seconds' => $wait, 'service_seconds' => (int) $seated->diffInSeconds($left),
            'cleaning_seconds' => 300, 'turnover_seconds' => 300,
            'flags' => $exceeded ? ['wait_exceeded' => true] : [], 'source' => 'ai',
        ]));
    }

    /** Local (Asia/Almaty) time of DATE as a UTC instant. */
    public static function local(string $hm, string $date = self::DATE): CarbonImmutable
    {
        return CarbonImmutable::parse("{$date} {$hm}", 'Asia/Almaty')->utc();
    }
}
