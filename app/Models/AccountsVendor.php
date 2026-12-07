<?php

namespace App\Models;

use App\Models\Concerns\HasAccountsDocumentAttachments;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsVendor extends Model
{
    use HasFactory, SoftDeletes, HasAccountsDocumentAttachments;

    protected $table = 'accounts_vendors';

    protected $fillable = [
        'company_id',
        'salutation',
        'first_name',
        'last_name',
        'name',
        'company_name',
        'display_name',
        'email',
        'country',
        'work_phone',
        'phone',
        'mobile',
        'vendor_language',
        'gstin_pan',
        'currency',
        'opening_balance',
        'payment_terms',
        'status',
        'remarks',
        'source',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'opening_balance' => 'decimal:2',
    ];

    public function getDisplayNameAttribute(): string
    {
        return $this->attributes['display_name'] ?? ($this->attributes['name'] ?? '');
    }

    public function getWorkPhoneAttribute(): ?string
    {
        return $this->attributes['work_phone'] ?? ($this->attributes['phone'] ?? null);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(AccountsItem::class, 'preferred_vendor_id');
    }
}
