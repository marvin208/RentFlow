<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentCorrectionRequest extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['requested_change' => 'array', 'reviewed_at' => 'datetime'];
    public function payment(): BelongsTo { return $this->belongsTo(Payment::class); }
    public function requester(): BelongsTo { return $this->belongsTo(User::class, 'requested_by'); }
    public function reviewer(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }
}
