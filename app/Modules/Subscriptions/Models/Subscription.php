<?php

namespace App\Modules\Subscriptions\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** One validity period bought by a client. */
class Subscription extends Model
{
    protected $table = 'subscriptions';

    protected $fillable = [
        'client_id', 'plan_id', 'plan_name', 'billing_cycle', 'employee_limit', 'plan_price', 'discount',
        'final_amount', 'start_date', 'end_date', 'grace_days', 'status', 'notes', 'notify_client',
        'created_by', 'updated_by',
    ];

    protected $casts = [
        'employee_limit' => 'integer',
        'plan_price' => 'float',
        'discount' => 'float',
        'final_amount' => 'float',
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'grace_days' => 'integer',
        'notify_client' => 'boolean',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function latestPayment(): HasOne
    {
        return $this->hasOne(Payment::class)->latestOfMany();
    }
}
