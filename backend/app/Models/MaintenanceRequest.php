<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MaintenanceRequest extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['scheduled_for' => 'datetime', 'resolved_at' => 'datetime'];
    public function unit(): BelongsTo { return $this->belongsTo(Unit::class); }
    public function lease(): BelongsTo { return $this->belongsTo(Lease::class); }
    public function requester(): BelongsTo { return $this->belongsTo(User::class, 'requested_by'); }
    public function updates(): HasMany { return $this->hasMany(MaintenanceUpdate::class); }
    public function attachments(): HasMany { return $this->hasMany(MaintenanceAttachment::class); }
}
