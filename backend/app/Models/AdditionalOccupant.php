<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdditionalOccupant extends Model
{
    protected $guarded = ['id'];
    public function rental(): BelongsTo { return $this->belongsTo(Rental::class); }
}
