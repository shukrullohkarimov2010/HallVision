<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CameraArea extends Model
{
    use BelongsToOrganization;

    protected $table = 'camera_areas';

    protected $guarded = ['id'];

    /** @var array<string, string> */
    protected $casts = [
        'geometry' => 'array',
    ];

    /** @return BelongsTo<Camera, $this> */
    public function camera(): BelongsTo
    {
        return $this->belongsTo(Camera::class);
    }
}
