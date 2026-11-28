<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeaseDocument extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['storage_path'];
    public function lease(): BelongsTo { return $this->belongsTo(Lease::class); }
}
