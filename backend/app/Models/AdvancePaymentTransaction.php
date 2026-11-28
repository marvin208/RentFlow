<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdvancePaymentTransaction extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['amount' => 'decimal:2'];
    public function advancePayment(): BelongsTo { return $this->belongsTo(AdvancePayment::class); }
    public function payment(): BelongsTo { return $this->belongsTo(Payment::class); }
    public function recorder(): BelongsTo { return $this->belongsTo(User::class, 'recorded_by'); }
}
