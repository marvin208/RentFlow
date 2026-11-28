<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RentalPaymentAllocation extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['amount' => 'decimal:2'];
    public function payment(): BelongsTo { return $this->belongsTo(Payment::class); }
}
