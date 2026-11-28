<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantInvitation extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['code_hash', 'code_encrypted'];
    protected $casts = ['expires_at' => 'datetime', 'used_at' => 'datetime', 'revoked_at' => 'datetime'];
    public function lease(): BelongsTo { return $this->belongsTo(Lease::class); }
    public function rental(): BelongsTo { return $this->belongsTo(Rental::class); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
}
