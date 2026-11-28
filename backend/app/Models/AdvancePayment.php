<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AdvancePayment extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['required_amount' => 'decimal:2'];
    public function rental(): BelongsTo { return $this->belongsTo(Rental::class); }
    public function transactions(): HasMany { return $this->hasMany(AdvancePaymentTransaction::class); }
    public function allocations(): HasMany { return $this->hasMany(AdvancePaymentAllocation::class); }
    public function usageRequests(): HasMany { return $this->hasMany(AdvanceUsageRequest::class); }
}
