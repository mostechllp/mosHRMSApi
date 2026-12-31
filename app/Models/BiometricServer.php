<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class BiometricServer extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'company_id',
        'name',
        'base_url',
        'auth_type',
        'username',
        'password',
        'timezone',
        'is_active',
        'last_synced_at',
        'last_sync_status',
        'last_sync_error',
    ];

    protected $hidden = ['password'];

    protected $casts = [
        'password' => 'encrypted',
        'is_active' => 'boolean',
        'last_synced_at' => 'datetime',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function employeeMaps()
    {
        return $this->hasMany(BiometricEmployeeMap::class);
    }

    public function punches()
    {
        return $this->hasMany(BiometricPunch::class);
    }
}
