<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ArchiveRecord extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['snapshot' => 'array', 'archived_at' => 'datetime', 'restored_at' => 'datetime', 'permanently_deleted_at' => 'datetime'];
    public function owner(): BelongsTo { return $this->belongsTo(User::class, 'owner_user_id'); }
    public function archiver(): BelongsTo { return $this->belongsTo(User::class, 'archived_by'); }
}
