<?php

namespace App\Console\Commands;

use App\Services\Edge\DeviceHealth;
use Illuminate\Console\Command;

/** Every minute: devices without a heartbeat for 5 minutes go offline, silent cameras are marked offline. */
class CheckOfflineDevices extends Command
{
    protected $signature = 'devices:check-offline';

    protected $description = 'Mark devices and cameras without a heartbeat as offline';

    public function handle(DeviceHealth $health): int
    {
        $stats = $health->checkOffline();
        $this->info("devices={$stats['devices']} cameras={$stats['cameras']}");

        return self::SUCCESS;
    }
}
