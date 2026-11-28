<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Message extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $casts = ['created_at' => 'datetime', 'edited_at' => 'datetime', 'deleted_at' => 'datetime'];
    public function attachments(): HasMany { return $this->hasMany(MessageAttachment::class); }
    public function conversation(): BelongsTo { return $this->belongsTo(Conversation::class); }
}
