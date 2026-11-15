<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\Iso;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

class AuditLogController extends Controller
{
    /** GET /audit-logs?action=&user_id=&from=&to= (owner / super admin), newest first. */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('audit.view');

        $data = $request->validate([
            'action' => ['sometimes', 'string', 'max:80'],
            'user_id' => ['sometimes', 'integer', 'min:1'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
        ]);

        $query = AuditLog::query()
            ->with('user:id,name')
            ->when(isset($data['action']), fn ($q) => $q->where('action', $data['action']))
            ->when(isset($data['user_id']), fn ($q) => $q->where('user_id', $data['user_id']))
            ->when(isset($data['from']), fn ($q) => $q->where('created_at', '>=', Carbon::parse($data['from'], 'UTC')->utc()))
            ->when(isset($data['to']), fn ($q) => $q->where('created_at', '<=', $this->upperBound($data['to'])))
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        return $this->paginated($query->paginate($this->perPage($request)), fn (AuditLog $l) => [
            'id' => $l->id,
            'action' => $l->action,
            'subject_type' => $l->subject_type,
            'subject_id' => $l->subject_id,
            'user' => $l->user ? ['id' => $l->user->id, 'name' => $l->user->name] : null,
            'before' => $l->before,
            'after' => $l->after,
            'ip' => $l->ip,
            'created_at' => Iso::format($l->created_at),
        ]);
    }

    /** A bare date ("2026-11-15") includes the whole day; a full timestamp is used as is. */
    private function upperBound(string $to): Carbon
    {
        $date = Carbon::parse($to, 'UTC')->utc();

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) === 1 ? $date->endOfDay() : $date;
    }
}
