<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Expense extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['receipt_path'];
    protected $casts = ['expense_date' => 'date', 'amount' => 'decimal:2'];
}
