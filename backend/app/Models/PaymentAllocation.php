<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentAllocation extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];
    public function payment(): BelongsTo { return $this->belongsTo(Payment::class); }
    public function charge(): BelongsTo { return $this->belongsTo(LeaseCharge::class, 'lease_charge_id'); }
}
