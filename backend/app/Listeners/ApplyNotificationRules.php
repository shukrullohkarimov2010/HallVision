<?php

namespace App\Listeners;

use App\Events\EdgeHealthChanged;
use App\Events\TableTransitioned;
use App\Services\Notifications\RuleEngine;
use Throwable;

/** Feeds committed table and device events into the rule engine. A notification problem never breaks processing. */
class ApplyNotificationRules
{
    public function __construct(private readonly RuleEngine $engine) {}

    public function handleTableTransitioned(TableTransitioned $e): void
    {
        try {
            $this->engine->onTableEvents($e->organizationId, $e->tableId, $e->eventIds, $e->live);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function handleEdgeHealthChanged(EdgeHealthChanged $e): void
    {
        try {
            $this->engine->onHealthEvent($e->eventId);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
