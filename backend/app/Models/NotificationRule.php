<?php

namespace App\Models;

use App\Enums\RuleType;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotificationRule extends Model
{
    use BelongsToOrganization;

    protected $table = 'notification_rules';

    protected $guarded = ['id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'recipient_roles' => 'array',
            'escalate_roles' => 'array',
            'quiet_hours' => 'array',
            'is_active' => 'boolean',
            'type' => RuleType::class,
        ];
    }

    /** @return BelongsTo<Venue, $this> */
    public function venue(): BelongsTo
    {
        return $this->belongsTo(Venue::class);
    }

    /** @return BelongsTo<Zone, $this> */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class);
    }
}
