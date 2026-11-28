<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TestReminderPreview extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $casts = ['preview_date' => 'date', 'preview_data' => 'array', 'created_at' => 'datetime'];
    public function landlord(): BelongsTo { return $this->belongsTo(User::class, 'landlord_id'); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
}
