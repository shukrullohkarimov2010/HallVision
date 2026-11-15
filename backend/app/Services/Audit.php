<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/** Writes to audit_logs (docs/01 section 8: every write operation on settings is audited). */
final class Audit
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public static function log(string $action, ?Model $subject = null, ?array $before = null, ?array $after = null, ?int $organizationId = null): AuditLog
    {
        $request = request();

        return Tenant::withoutScope(fn () => AuditLog::create([
            'organization_id' => $organizationId ?? $subject?->getAttribute('organization_id') ?? Tenant::id(),
            'user_id' => Auth::id(),
            'action' => $action,
            'subject_type' => $subject ? class_basename($subject) : 'system',
            'subject_id' => $subject?->getKey(),
            'before' => $before,
            'after' => $after,
            'ip' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
        ]));
    }

    /**
     * Changed attributes only: [before, after] limited to keys that differ.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function diff(array $old, array $new): array
    {
        $before = [];
        $after = [];
        foreach ($new as $key => $value) {
            if (($old[$key] ?? null) != $value) {
                $before[$key] = $old[$key] ?? null;
                $after[$key] = $value;
            }
        }

        return [$before, $after];
    }
}
