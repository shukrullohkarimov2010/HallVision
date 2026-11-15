<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MetricsHourly extends Model
{
    use BelongsToOrganization;

    protected $table = 'metrics_hourly';

    protected $guarded = ['id'];

    /** @var array<string, string> */
    protected $casts = [
        'bucket_start' => 'datetime',
        'occupancy_avg' => 'float',
        'occupied_tables_avg' => 'float',
    ];

    /** @return BelongsTo<Venue, $this> */
    public function venue(): BelongsTo
    {
        return $this->belongsTo(Venue::class);
    }
}
