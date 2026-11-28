<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ActivityLog extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $casts = ['before_data' => 'array', 'after_data' => 'array', 'created_at' => 'datetime'];
    public function actor(): BelongsTo { return $this->belongsTo(User::class, 'actor_user_id'); }
}
