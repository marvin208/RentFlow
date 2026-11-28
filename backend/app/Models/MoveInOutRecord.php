<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MoveInOutRecord extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['event_date' => 'date', 'inspection_details' => 'array'];
    public function rental(): BelongsTo { return $this->belongsTo(Rental::class); }
    public function recorder(): BelongsTo { return $this->belongsTo(User::class, 'recorded_by'); }
}
