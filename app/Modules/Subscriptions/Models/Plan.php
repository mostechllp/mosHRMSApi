<?php

namespace App\Modules\Subscriptions\Models;

use Illuminate\Database\Eloquent\Model;

class Plan extends Model
{
    public const CYCLES = ['monthly', 'yearly'];

    protected $table = 'subscription_plans';

    protected $fillable = ['name', 'billing_cycle', 'price', 'employee_limit', 'status'];

    protected $attributes = ['status' => 'active'];

    protected $casts = ['price' => 'float', 'employee_limit' => 'integer'];

    protected $appends = ['display_name'];

    /** "Yearly Pro" */
    public function getDisplayNameAttribute(): string
    {
        return ucfirst($this->billing_cycle) . ' ' . $this->name;
    }
}
