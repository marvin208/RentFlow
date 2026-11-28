<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Services\RentFlowReminderLifecycle;

class RentCharge extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['due_date' => 'date', 'settled_at' => 'datetime', 'amount' => 'decimal:2'];
    protected static function booted(): void
    {
        static::updated(function (RentCharge $charge) {
            if ($charge->wasChanged(['due_date', 'status'])) app(RentFlowReminderLifecycle::class)->syncRentCharge($charge);
        });
    }
    public function rental(): BelongsTo { return $this->belongsTo(Rental::class); }
    public function payments() { return $this->hasMany(Payment::class); }
    public function advanceUsageRequests() { return $this->hasMany(AdvanceUsageRequest::class); }
}
