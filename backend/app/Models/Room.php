<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Room extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['monthly_rent' => 'decimal:2', 'archived_at' => 'datetime'];
    public function landlord(): BelongsTo { return $this->belongsTo(User::class, 'landlord_id'); }
    public function rentals(): HasMany { return $this->hasMany(Rental::class); }
}
