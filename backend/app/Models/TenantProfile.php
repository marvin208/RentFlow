<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantProfile extends Model
{
    protected $fillable = ['user_id', 'full_name', 'gender', 'contact_number', 'address', 'emergency_contact_name', 'emergency_contact_number'];
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}
