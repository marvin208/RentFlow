<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SecurityDeposit extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['required_amount' => 'decimal:2'];
    public function rental(): BelongsTo { return $this->belongsTo(Rental::class); }
    public function transactions(): HasMany { return $this->hasMany(SecurityDepositTransaction::class); }
    public function deductions(): HasMany { return $this->hasMany(DepositDeduction::class); }
}
