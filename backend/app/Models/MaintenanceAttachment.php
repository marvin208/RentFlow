<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MaintenanceAttachment extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $hidden = ['storage_path'];
    public function maintenanceRequest(): BelongsTo { return $this->belongsTo(MaintenanceRequest::class); }
}
