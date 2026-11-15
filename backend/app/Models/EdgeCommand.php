<?php

namespace App\Models;

use App\Enums\CommandType;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EdgeCommand extends Model
{
    use BelongsToOrganization;

    protected $table = 'edge_commands';

    protected $guarded = ['id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'result' => 'array',
            'type' => CommandType::class,
            'sent_at' => 'datetime',
            'done_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<EdgeDevice, $this> */
    public function edgeDevice(): BelongsTo
    {
        return $this->belongsTo(EdgeDevice::class);
    }
}
