<?php

namespace App\Console\Commands;

use App\Models\Venue;
use App\Services\Analytics\DemoHistoryGenerator;
use App\Support\Tenant;
use Illuminate\Console\Command;
use InvalidArgumentException;

/** Fills a venue with synthetic history (sessions, flow, rollups): php artisan demo:history --days=30 */
class DemoHistory extends Command
{
    protected $signature = 'demo:history {--days=30 : number of past days} {--venue= : venue id (default: "Demo Cafe Almaty", else the first venue)} {--seed=42 : random seed} {--force : allow in production}';

    protected $description = 'Generate demo history (sessions, flow counts, metrics) for a venue';

    public function handle(DemoHistoryGenerator $generator): int
    {
        if (app()->isProduction() && ! $this->option('force')) {
            $this->error('Refusing to generate demo data in production (use --force).');

            return self::FAILURE;
        }

        $venue = Tenant::withoutScope(fn () => $this->option('venue')
            ? Venue::query()->find($this->option('venue'))
            : (Venue::query()->where('name', 'Demo Cafe Almaty')->first() ?? Venue::query()->orderBy('id')->first()));
        if ($venue === null) {
            $this->error('Venue not found.');

            return self::FAILURE;
        }

        try {
            $result = $generator->generate($venue, (int) $this->option('days'), (int) $this->option('seed'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("venue {$venue->id}: {$result['days']} day(s), {$result['sessions']} sessions, {$result['flow_rows']} flow rows");

        return self::SUCCESS;
    }
}
