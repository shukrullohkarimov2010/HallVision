<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FlowCount extends Model
{
    use BelongsToOrganization;

    protected $table = 'flow_counts';

    protected $guarded = ['id', 'area_key'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'bucket_start' => 'datetime',
            'present_avg' => 'float',
            'queue_avg' => 'float',
        ];
    }

    /** @return BelongsTo<Camera, $this> */
    public function camera(): BelongsTo
    {
        return $this->belongsTo(Camera::class);
    }

    /** @return BelongsTo<CameraArea, $this> */
    public function area(): BelongsTo
    {
        return $this->belongsTo(CameraArea::class);
    }
}
