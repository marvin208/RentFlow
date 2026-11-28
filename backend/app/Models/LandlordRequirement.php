<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LandlordRequirement extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['requirements' => 'array'];
    public function landlord(): BelongsTo { return $this->belongsTo(User::class, 'landlord_id'); }
    public function submissions(): HasMany { return $this->hasMany(TenantRequirementSubmission::class, 'landlord_requirements_id'); }
}
