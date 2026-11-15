<?php

namespace App\Models;

use App\Enums\EdgeDeviceStatus;
use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\EdgeDeviceFactory;
use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EdgeDevice extends Model implements AuthenticatableContract
{
    /** @use HasFactory<EdgeDeviceFactory> */
    use Authenticatable, BelongsToOrganization, HasFactory;

    protected $table = 'edge_devices';

    protected $guarded = ['id'];

    protected $hidden = ['token_hash', 'activation_code_hash'];

    /** @var array<string, string> */
    protected $casts = [
        'metrics' => 'array',
        'status' => EdgeDeviceStatus::class,
        'last_heartbeat_at' => 'datetime',
        'activation_expires_at' => 'datetime',
        'config_version' => 'integer',
    ];

    /** @return BelongsTo<Venue, $this> */
    public function venue(): BelongsTo
    {
        return $this->belongsTo(Venue::class);
    }

    /** @return HasMany<Camera, $this> */
    public function cameras(): HasMany
    {
        return $this->hasMany(Camera::class);
    }

    /** @return HasMany<EdgeCommand, $this> */
    public function commands(): HasMany
    {
        return $this->hasMany(EdgeCommand::class);
    }
}
