<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TableSession extends Model
{
    use BelongsToOrganization;

    /** DATETIME(3) columns: keep milliseconds (thresholds are compared to the millisecond). */
    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $table = 'table_sessions';

    protected $guarded = ['id', 'open_table_id'];

    /** @var array<string, string> */
    protected $casts = [
        'flags' => 'array',
        'seated_at' => 'datetime',
        'first_service_at' => 'datetime',
        'left_at' => 'datetime',
        'cleaning_started_at' => 'datetime',
        'cleaned_at' => 'datetime',
        'closed_at' => 'datetime',
        'guests_avg' => 'float',
    ];

    /** @return BelongsTo<Table, $this> */
    public function table(): BelongsTo
    {
        return $this->belongsTo(Table::class);
    }

    /** @return BelongsTo<Venue, $this> */
    public function venue(): BelongsTo
    {
        return $this->belongsTo(Venue::class);
    }

    /** @return BelongsTo<User, $this> */
    public function waiter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'waiter_user_id');
    }

    /** @return HasMany<TableEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(TableEvent::class, 'session_id');
    }
}
