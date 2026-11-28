<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentProof extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $hidden = ['storage_path'];
    public function payment(): BelongsTo { return $this->belongsTo(Payment::class); }
}
