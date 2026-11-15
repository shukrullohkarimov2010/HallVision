<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Clip extends Model
{
    use BelongsToOrganization;

    protected $table = 'clips';

    /** `deleted_at` is set by DELETE /clips/{id} and by clips:purge; such clips vanish from every query. */
    protected static function booted(): void
    {
        static::addGlobalScope('not_deleted', fn ($builder) => $builder->whereNull('clips.deleted_at'));
    }

    protected $guarded = ['id'];

    /** @var array<string, string> */
    protected $casts = [
        'faces_blurred' => 'boolean',
        'expires_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    /** @return BelongsTo<Camera, $this> */
    public function camera(): BelongsTo
    {
        return $this->belongsTo(Camera::class);
    }

    /** @return BelongsTo<TableEvent, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(TableEvent::class, 'event_id');
    }

    /** @return HasMany<ClipAccessLog, $this> */
    public function accessLogs(): HasMany
    {
        return $this->hasMany(ClipAccessLog::class);
    }
}
