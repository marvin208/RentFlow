<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class TenantConcern extends Model
{
    use SoftDeletes;

    protected $guarded = ['id'];
    protected $casts = ['responded_at' => 'datetime', 'resolved_at' => 'datetime'];
    public function rental(): BelongsTo { return $this->belongsTo(Rental::class); }
    public function tenant(): BelongsTo { return $this->belongsTo(User::class, 'tenant_user_id'); }
    public function landlord(): BelongsTo { return $this->belongsTo(User::class, 'landlord_id'); }
}
