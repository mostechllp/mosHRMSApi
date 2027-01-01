<?php

namespace App\Modules\Subscriptions\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Client extends Model
{
    protected $table = 'subscription_clients';

    protected $fillable = ['name', 'contact_person', 'email', 'phone', 'domain', 'suspended_at', 'last_reminded_on'];

    protected $casts = [
        'suspended_at' => 'datetime',
        'last_reminded_on' => 'date:Y-m-d',
    ];

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }
}
