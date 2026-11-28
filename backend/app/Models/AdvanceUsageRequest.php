<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdvanceUsageRequest extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['reviewed_at' => 'datetime'];
    public function advancePayment(): BelongsTo { return $this->belongsTo(AdvancePayment::class); }
    public function rentCharge(): BelongsTo { return $this->belongsTo(RentCharge::class); }
    public function requester(): BelongsTo { return $this->belongsTo(User::class, 'requested_by'); }
    public function reviewer(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }
    public function allocation() { return $this->hasOne(AdvancePaymentAllocation::class); }
}
