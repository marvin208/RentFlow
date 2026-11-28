<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Conversation extends Model
{
    protected $guarded = ['id'];
    public function participants(): BelongsToMany { return $this->belongsToMany(User::class, 'conversation_participants')->withPivot(['joined_at', 'last_read_at']); }
    public function messages(): HasMany { return $this->hasMany(Message::class); }
}
