<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantRequirementSubmission extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['responses' => 'array', 'requirements_snapshot' => 'array', 'reviewed_at' => 'datetime'];
    public function requirements(): BelongsTo { return $this->belongsTo(LandlordRequirement::class, 'landlord_requirements_id'); }
    public function invitation(): BelongsTo { return $this->belongsTo(TenantInvitation::class, 'tenant_invitation_id'); }
    public function tenant(): BelongsTo { return $this->belongsTo(User::class, 'tenant_user_id'); }
    public function reviewer(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }
}
