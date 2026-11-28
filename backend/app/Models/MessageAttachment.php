<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MessageAttachment extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $hidden = ['storage_path'];
    public function message(): BelongsTo { return $this->belongsTo(Message::class); }
}
