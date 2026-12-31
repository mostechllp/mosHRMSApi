<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BiometricEmployeeMap extends Model
{
    protected $fillable = [
        'biometric_server_id',
        'emp_code',
        'user_id',
    ];

    public function server()
    {
        return $this->belongsTo(BiometricServer::class, 'biometric_server_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
