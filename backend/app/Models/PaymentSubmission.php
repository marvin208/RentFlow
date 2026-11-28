<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentSubmission extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['receipt_path'];
    protected $casts = ['submitted_at' => 'datetime'];
    public function payment(): BelongsTo { return $this->belongsTo(Payment::class); }
    public function submitter(): BelongsTo { return $this->belongsTo(User::class, 'submitted_by'); }
}
