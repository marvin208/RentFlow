<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Unit extends Model
{
    protected $guarded = ['id'];
    public function property(): BelongsTo { return $this->belongsTo(Property::class); }
    public function leases(): HasMany { return $this->hasMany(Lease::class); }
    public function amenities(): BelongsToMany { return $this->belongsToMany(Amenity::class, 'unit_amenities'); }
}
