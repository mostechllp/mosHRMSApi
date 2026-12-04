<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsBankTransaction extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'accounts_bank_transactions';

    protected $fillable = [
        'company_id',
        'bank_account_id',
        'document_id',
        'transaction_date',
        'description',
        'reference_number',
        'transaction_type',
        'amount',
        'running_balance',
        'currency',
        'status',
        'matched_type',
        'matched_id',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'transaction_date' => 'date:Y-m-d',
        'amount' => 'decimal:2',
        'running_balance' => 'decimal:2',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(AccountsBankAccount::class, 'bank_account_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(AccountsDocument::class, 'document_id');
    }

    public function matched(): MorphTo
    {
        return $this->morphTo();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
