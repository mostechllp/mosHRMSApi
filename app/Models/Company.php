<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

use Illuminate\Database\Eloquent\SoftDeletes;

class Company extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'organization_id',
        'company_name',
        'company_type',
        'country',
        'default_currency',
        'phone',
        'email',
        'logo',
        'address',
        'trade_license',
        'trade_license_expiry',
        'establishment_card_expiry'
    ];

    protected $casts = [
        'trade_license' => 'string'
    ];

    public function organization()
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function attendanceLogs()
    {
        return $this->hasMany(AttendanceLog::class);
    }
}
