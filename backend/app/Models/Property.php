<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Property extends Model
{
    use SoftDeletes;
    protected $guarded = ['id'];
    public function landlord(): BelongsTo { return $this->belongsTo(User::class, 'landlord_id'); }
    public function units(): HasMany { return $this->hasMany(Unit::class); }
    public function images(): HasMany { return $this->hasMany(PropertyImage::class)->orderBy('sort_order'); }
    public function amenities(): BelongsToMany { return $this->belongsToMany(Amenity::class, 'property_amenities'); }
}
