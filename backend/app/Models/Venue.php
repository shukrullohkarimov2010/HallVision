<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\VenueFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Venue extends Model
{
    /** @use HasFactory<VenueFactory> */
    use BelongsToOrganization, HasFactory, SoftDeletes;

    protected $table = 'venues';

    protected $guarded = ['id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'working_hours' => 'array',
            'settings' => 'array',
            'privacy' => 'array',
        ];
    }

    /** @return HasMany<Zone, $this> */
    public function zones(): HasMany
    {
        return $this->hasMany(Zone::class);
    }

    /** @return HasMany<Table, $this> */
    public function tables(): HasMany
    {
        return $this->hasMany(Table::class);
    }

    /** @return HasMany<Camera, $this> */
    public function cameras(): HasMany
    {
        return $this->hasMany(Camera::class);
    }

    /** @return HasMany<EdgeDevice, $this> */
    public function edgeDevices(): HasMany
    {
        return $this->hasMany(EdgeDevice::class);
    }

    /** @return HasMany<NotificationRule, $this> */
    public function notificationRules(): HasMany
    {
        return $this->hasMany(NotificationRule::class);
    }
}
