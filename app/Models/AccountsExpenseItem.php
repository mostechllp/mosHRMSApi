<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsExpenseItem extends Model
{
    use HasFactory;

    protected $table = 'accounts_expense_items';

    protected $fillable = [
        'expense_id',
        'expense_account',
        'description',
        'amount',
        'sort_order',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'sort_order' => 'integer',
    ];

    public function expense(): BelongsTo
    {
        return $this->belongsTo(AccountsExpense::class, 'expense_id');
    }
}
