<?php

namespace App\Services;

use App\Models\ActivityLog;
use Illuminate\Http\Request;

class AuditLogger
{
    public function record(?int $actorId, string $action, string $type, int|string $id, ?array $before = null, ?array $after = null, ?Request $request = null): void
    {
        ActivityLog::create([
            'actor_user_id' => $actorId,
            'action' => $action,
            'record_type' => $type,
            'record_id' => (string) $id,
            'before_data' => $before,
            'after_data' => $after,
            'ip_address' => $request?->ip(),
        ]);
    }
}
