<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class DeliveryChallan extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'delivery_challans';

    protected $fillable = [
        'company_id',
        'customer_id',
        'customer_name',
        'challan_number',
        'challan_date',
        'challan_type',
        'subject',
        'customer_notes',
        'terms_and_conditions',
        'subtotal',
        'gst_amount',
        'total',
        'currency',
        'status',
        'source',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'challan_date' => 'date:Y-m-d',
        'subtotal'     => 'decimal:2',
        'gst_amount'   => 'decimal:2',
        'total'        => 'decimal:2',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(AccountsCustomer::class, 'customer_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(DeliveryChallanItem::class, 'delivery_challan_id');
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
