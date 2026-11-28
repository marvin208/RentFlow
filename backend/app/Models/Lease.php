<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Lease extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['move_in_date' => 'date', 'lease_end_date' => 'date', 'move_out_date' => 'date'];
    public function unit(): BelongsTo { return $this->belongsTo(Unit::class); }
    public function property(): BelongsTo { return $this->belongsTo(Property::class); }
    public function landlord(): BelongsTo { return $this->belongsTo(User::class, 'landlord_id'); }
    public function tenant(): BelongsTo { return $this->belongsTo(User::class, 'tenant_user_id'); }
    public function invitations(): HasMany { return $this->hasMany(TenantInvitation::class); }
    public function charges(): HasMany { return $this->hasMany(LeaseCharge::class); }
    public function payments(): HasMany { return $this->hasMany(Payment::class); }
}
