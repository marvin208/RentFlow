<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdvancePaymentAllocation extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $casts = ['amount' => 'decimal:2', 'created_at' => 'datetime'];
    public function request(): BelongsTo { return $this->belongsTo(AdvanceUsageRequest::class, 'advance_usage_request_id'); }
    public function advancePayment(): BelongsTo { return $this->belongsTo(AdvancePayment::class); }
    public function rentCharge(): BelongsTo { return $this->belongsTo(RentCharge::class); }
    public function approver(): BelongsTo { return $this->belongsTo(User::class, 'approved_by'); }
    public function settlementRecord(): BelongsTo { return $this->belongsTo(MoveInOutRecord::class, 'settlement_record_id'); }
}
