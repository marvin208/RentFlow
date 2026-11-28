<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Amenity extends Model
{
    protected $guarded = ['id'];
    public function properties(): BelongsToMany { return $this->belongsToMany(Property::class, 'property_amenities'); }
    public function units(): BelongsToMany { return $this->belongsToMany(Unit::class, 'unit_amenities'); }
}
