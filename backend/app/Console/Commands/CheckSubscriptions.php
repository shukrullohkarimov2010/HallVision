<?php

namespace App\Console\Commands;

use App\Enums\OrganizationStatus;
use App\Models\Organization;
use App\Models\Subscription;
use App\Services\Audit;
use App\Support\Tenant;
use Illuminate\Console\Command;

/**
 * Daily: ends trials without a paid subscription (-> suspended), marks overdue subscriptions past_due and
 * suspends organizations that stay unpaid longer than the grace period.
 */
class CheckSubscriptions extends Command
{
    /** Days an overdue paying organization keeps working before it is suspended. */
    public const PAST_DUE_GRACE_DAYS = 3;

    protected $signature = 'subscriptions:check';

    protected $description = 'End expired trials and handle overdue subscriptions';

    public function handle(): int
    {
        $suspended = 0;
        $activated = 0;
        $pastDue = 0;

        Tenant::withoutScope(function () use (&$suspended, &$activated, &$pastDue): void {
            // 1. Trials that have ended.
            Organization::query()
                ->where('status', OrganizationStatus::Trial->value)
                ->whereNotNull('trial_ends_at')
                ->where('trial_ends_at', '<=', now())
                ->each(function (Organization $org) use (&$suspended, &$activated): void {
                    $paid = Subscription::query()
                        ->where('organization_id', $org->id)
                        ->where('status', 'active')
                        ->where('current_period_end', '>', now())
                        ->exists();

                    if ($paid) {
                        $org->forceFill(['status' => OrganizationStatus::Active])->save();
                        Audit::log('organization.activated', $org, ['status' => 'trial'], ['status' => 'active'], $org->id);
                        $activated++;

                        return;
                    }

                    $org->forceFill(['status' => OrganizationStatus::Suspended])->save();
                    Audit::log('organization.suspended', $org, ['status' => 'trial'], ['status' => 'suspended', 'reason' => 'trial_ended'], $org->id);
                    $suspended++;
                });

            // 2. Active subscriptions whose paid period is over.
            Subscription::query()
                ->where('status', 'active')
                ->where('current_period_end', '<=', now())
                ->each(function (Subscription $sub) use (&$pastDue): void {
                    $sub->forceFill(['status' => 'past_due'])->save();
                    $pastDue++;
                });

            // 3. Past-due beyond the grace period: suspend the organization (unless something newer is paid).
            Subscription::query()
                ->where('status', 'past_due')
                ->where('current_period_end', '<=', now()->subDays(self::PAST_DUE_GRACE_DAYS))
                ->each(function (Subscription $sub) use (&$suspended): void {
                    $org = Organization::query()->find($sub->organization_id);
                    if (! $org || $org->status !== OrganizationStatus::Active) {
                        return;
                    }
                    $org->forceFill(['status' => OrganizationStatus::Suspended])->save();
                    Audit::log('organization.suspended', $org, ['status' => 'active'], ['status' => 'suspended', 'reason' => 'past_due'], $org->id);
                    $suspended++;
                });
        });

        $this->info("suspended={$suspended} activated={$activated} past_due={$pastDue}");

        return self::SUCCESS;
    }
}
