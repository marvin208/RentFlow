<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['paid_at' => 'datetime', 'verified_at' => 'datetime', 'amount' => 'decimal:2'];
    public function lease(): BelongsTo { return $this->belongsTo(Lease::class); }
    public function rental(): BelongsTo { return $this->belongsTo(Rental::class); }
    public function rentCharge(): BelongsTo { return $this->belongsTo(RentCharge::class); }
    public function payer(): BelongsTo { return $this->belongsTo(User::class, 'payer_user_id'); }
    public function verifier(): BelongsTo { return $this->belongsTo(User::class, 'verified_by'); }
    public function allocations() { return $this->hasMany(PaymentAllocation::class); }
    public function initialAllocations() { return $this->hasMany(RentalPaymentAllocation::class); }
    public function proofs() { return $this->hasMany(PaymentProof::class); }
    public function submission() { return $this->hasOne(PaymentSubmission::class); }
}
