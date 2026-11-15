<?php

namespace App\Models;

use App\Enums\CameraStatus;
use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\CameraFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Camera extends Model
{
    /** @use HasFactory<CameraFactory> */
    use BelongsToOrganization, HasFactory, SoftDeletes;

    protected $table = 'cameras';

    protected $guarded = ['id'];

    protected $hidden = ['rtsp_url_encrypted'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'status' => CameraStatus::class,
            'last_frame_at' => 'datetime',
            'snapshot_at' => 'datetime',
            'fps_target' => 'integer',
            'rtsp_url_encrypted' => 'encrypted',
        ];
    }

    /** @return BelongsTo<Venue, $this> */
    public function venue(): BelongsTo
    {
        return $this->belongsTo(Venue::class);
    }

    /** @return BelongsTo<EdgeDevice, $this> */
    public function edgeDevice(): BelongsTo
    {
        return $this->belongsTo(EdgeDevice::class);
    }

    /** @return HasMany<TableRoi, $this> */
    public function rois(): HasMany
    {
        return $this->hasMany(TableRoi::class);
    }

    /** @return HasMany<CameraArea, $this> */
    public function areas(): HasMany
    {
        return $this->hasMany(CameraArea::class);
    }
}
