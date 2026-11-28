<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PropertyImage extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $hidden = ['storage_path'];
    public function property(): BelongsTo { return $this->belongsTo(Property::class); }
}
