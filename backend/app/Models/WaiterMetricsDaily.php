<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WaiterMetricsDaily extends Model
{
    use BelongsToOrganization;

    protected $table = 'waiter_metrics_daily';

    protected $guarded = ['id'];

    /** @var array<string, string> */
    protected $casts = [
        'bucket_date' => 'date',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
