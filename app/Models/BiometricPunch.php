<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BiometricPunch extends Model
{
    protected $fillable = [
        'biometric_server_id',
        'transaction_id',
        'emp_code',
        'user_id',
        'punch_time',
        'punch_state',
        'verify_type',
        'terminal_sn',
        'terminal_alias',
        'upload_time',
        'raw',
        'processed_at',
    ];

    protected $casts = [
        // Wall-clock times: serialize without a UTC marker.
        'punch_time' => 'datetime:Y-m-d H:i:s',
        'upload_time' => 'datetime:Y-m-d H:i:s',
        'raw' => 'array',
        'processed_at' => 'datetime',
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
