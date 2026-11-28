<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LandlordDeletionRequest extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['last_activity_at' => 'datetime', 'warning_email_sent_at' => 'datetime', 'grace_period_started_at' => 'datetime', 'purge_eligible_at' => 'datetime', 'cancelled_at' => 'datetime', 'purge_enabled' => 'boolean'];
    public function landlord(): BelongsTo { return $this->belongsTo(User::class, 'landlord_user_id'); }
}
