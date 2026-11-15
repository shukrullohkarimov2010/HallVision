<?php

namespace App\Models;

use App\Enums\EventSource;
use App\Enums\EventType;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TableEvent extends Model
{
    use BelongsToOrganization;

    /** The table has no created_at / updated_at: the moment of receipt is `received_at`. */
    const CREATED_AT = 'received_at';

    const UPDATED_AT = null;

    /** DATETIME(3) columns: keep milliseconds (thresholds are compared to the millisecond). */
    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $table = 'table_events';

    protected $guarded = ['id'];

    /** @var array<string, string> */
    protected $casts = [
        'payload' => 'array',
        'type' => EventType::class,
        'source' => EventSource::class,
        'occurred_at' => 'datetime',
        'received_at' => 'datetime',
        'confidence' => 'float',
    ];

    /** @return BelongsTo<Table, $this> */
    public function table(): BelongsTo
    {
        return $this->belongsTo(Table::class);
    }

    /** @return BelongsTo<TableSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(TableSession::class);
    }

    /** @return BelongsTo<Camera, $this> */
    public function camera(): BelongsTo
    {
        return $this->belongsTo(Camera::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Clip, $this> */
    public function clip(): BelongsTo
    {
        return $this->belongsTo(Clip::class);
    }
}
