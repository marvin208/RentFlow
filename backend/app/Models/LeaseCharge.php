<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LeaseCharge extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['billing_period_start' => 'date', 'billing_period_end' => 'date', 'due_date' => 'date', 'amount' => 'decimal:2'];
    public function lease(): BelongsTo { return $this->belongsTo(Lease::class); }
    public function allocations(): HasMany { return $this->hasMany(PaymentAllocation::class); }
}
