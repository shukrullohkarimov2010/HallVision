<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MetricsDaily extends Model
{
    use BelongsToOrganization;

    protected $table = 'metrics_daily';

    protected $guarded = ['id'];

    /** @var array<string, string> */
    protected $casts = [
        'bucket_date' => 'date',
        'occupancy_avg' => 'float',
        'occupied_tables_avg' => 'float',
    ];

    /** @return BelongsTo<Venue, $this> */
    public function venue(): BelongsTo
    {
        return $this->belongsTo(Venue::class);
    }
}
