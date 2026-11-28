<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use App\Services\RentFlowReminderLifecycle;

class Rental extends Model
{
    protected $guarded = ['id'];
    protected $casts = [
        'monthly_rent' => 'decimal:2', 'advance_required' => 'decimal:2', 'security_deposit_required' => 'decimal:2',
        'planned_move_in_date' => 'date', 'actual_move_in_date' => 'date', 'planned_move_out_date' => 'date', 'actual_move_out_date' => 'date',
    ];
    protected static function booted(): void
    {
        static::updated(function (Rental $rental) {
            if ($rental->wasChanged(['planned_move_in_date', 'actual_move_in_date', 'planned_move_out_date', 'actual_move_out_date', 'status', 'tenant_user_id'])) {
                app(RentFlowReminderLifecycle::class)->syncRental($rental);
            }
        });
    }
    public function landlord(): BelongsTo { return $this->belongsTo(User::class, 'landlord_id'); }
    public function tenant(): BelongsTo { return $this->belongsTo(User::class, 'tenant_user_id'); }
    public function room(): BelongsTo { return $this->belongsTo(Room::class); }
    public function additionalOccupants(): HasMany { return $this->hasMany(AdditionalOccupant::class); }
    public function invitations(): HasMany { return $this->hasMany(TenantInvitation::class); }
    public function rentCharges(): HasMany { return $this->hasMany(RentCharge::class); }
    public function payments(): HasMany { return $this->hasMany(Payment::class); }
    public function advancePayment(): HasOne { return $this->hasOne(AdvancePayment::class); }
    public function securityDeposit(): HasOne { return $this->hasOne(SecurityDeposit::class); }
    public function moveRecords(): HasMany { return $this->hasMany(MoveInOutRecord::class); }
}
