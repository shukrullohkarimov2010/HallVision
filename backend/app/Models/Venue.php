<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Support\Tenant;
use Database\Factories\VenueFactory;
use Illuminate\Database\Eloquent\Builder;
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

    /** @var array<string, string> */
    protected $casts = [
        'working_hours' => 'array',
        'settings' => 'array',
        'privacy' => 'array',
    ];

    /**
     * Venues the user may see: all for super admins and organization-wide members, otherwise only own venues.
     *
     * @param  Builder<Venue>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->is_super_admin) {
            return;
        }

        $memberships = $user->memberships()->where('organization_id', Tenant::id())->get();
        if ($memberships->contains(fn (Membership $m) => $m->venue_id === null)) {
            return;
        }

        $query->whereIn('id', $memberships->pluck('venue_id')->filter()->all());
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
