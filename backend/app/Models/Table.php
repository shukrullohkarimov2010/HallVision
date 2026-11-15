<?php

namespace App\Models;

use App\Enums\TableStatus;
use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\TableFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property TableStatus $status
 */
class Table extends Model
{
    /** @use HasFactory<TableFactory> */
    use BelongsToOrganization, HasFactory, SoftDeletes;

    /** DATETIME(3) columns: keep milliseconds (thresholds are compared to the millisecond). */
    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $table = 'tables';

    protected $guarded = ['id', 'number_active'];

    /** @var array<string, string> */
    protected $casts = [
        'layout' => 'array',
        'status' => TableStatus::class,
        'status_since' => 'datetime',
        'status_locked_until' => 'datetime',
        'fsm_state' => 'array',
        'is_active' => 'boolean',
        'seats' => 'integer',
    ];

    /** @return BelongsTo<Venue, $this> */
    public function venue(): BelongsTo
    {
        return $this->belongsTo(Venue::class);
    }

    /** @return BelongsTo<Zone, $this> */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class);
    }

    /** @return BelongsTo<TableSession, $this> */
    public function currentSession(): BelongsTo
    {
        return $this->belongsTo(TableSession::class, 'current_session_id');
    }

    /** @return HasMany<TableSession, $this> */
    public function sessions(): HasMany
    {
        return $this->hasMany(TableSession::class);
    }

    /** @return HasMany<TableRoi, $this> */
    public function rois(): HasMany
    {
        return $this->hasMany(TableRoi::class);
    }
}
