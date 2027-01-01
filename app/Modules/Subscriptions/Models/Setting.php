<?php

namespace App\Modules\Subscriptions\Models;

use Illuminate\Database\Eloquent\Model;

/** Single-row settings table. */
class Setting extends Model
{
    protected $table = 'subscription_settings';

    protected $fillable = [
        'upi_id', 'payee_name', 'qr_code_path', 'grace_days', 'reminder_days',
        'block_employee_login', 'keep_admin_billing_access', 'allow_read_only', 'disable_payroll',
    ];

    protected $hidden = ['id', 'qr_code_path', 'created_at'];

    protected $appends = ['has_qr_code'];

    protected $attributes = [
        'grace_days' => 7,
        'reminder_days' => '[30,7,1]',
        'block_employee_login' => true,
        'keep_admin_billing_access' => true,
        'allow_read_only' => true,
        'disable_payroll' => false,
    ];

    protected $casts = [
        'grace_days' => 'integer',
        'reminder_days' => 'array',
        'block_employee_login' => 'boolean',
        'keep_admin_billing_access' => 'boolean',
        'allow_read_only' => 'boolean',
        'disable_payroll' => 'boolean',
    ];

    public function getHasQrCodeAttribute(): bool
    {
        return $this->qr_code_path !== null;
    }

    /** The saved settings, or unsaved defaults. */
    public static function current(): self
    {
        return static::query()->orderBy('id')->first() ?? new static();
    }
}
