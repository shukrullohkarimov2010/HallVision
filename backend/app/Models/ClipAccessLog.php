<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClipAccessLog extends Model
{
    public $timestamps = false;

    protected $table = 'clip_access_logs';

    protected $guarded = ['id'];

    /** @var array<string, string> */
    protected $casts = [
        'accessed_at' => 'datetime',
    ];

    /** @return BelongsTo<Clip, $this> */
    public function clip(): BelongsTo
    {
        return $this->belongsTo(Clip::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
