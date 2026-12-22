<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class RegionalSetting extends Model
{
    protected $fillable = [
        'company_id',
        'country',
        'default_currency',
        'previous_currency',
        'last_exchange_rate',
        'rate_source',
        'currency_updated_at',
        'updated_by',
    ];

    protected $casts = [
        'last_exchange_rate' => 'float',
        'currency_updated_at' => 'datetime',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    /**
     * Resolve the active regional setting for a given company (or global default).
     */
    public static function resolveForCompany(?int $companyId = null): self
    {
        try {
            if (Schema::hasTable('regional_settings')) {
                if ($companyId) {
                    $companySetting = static::where('company_id', $companyId)->first();
                    if ($companySetting) {
                        return $companySetting;
                    }
                }

                $globalSetting = static::whereNull('company_id')->first() ?? static::first();
                if ($globalSetting) {
                    return $globalSetting;
                }
            }
        } catch (\Throwable $e) {
            // Fall through to in-memory default if DB/table is unavailable
        }

        return new static([
            'company_id'       => $companyId,
            'country'          => 'United Arab Emirates',
            'default_currency' => 'AED',
        ]);
    }

    /**
     * Get the current default ISO currency code across HRMS.
     */
    public static function getDefaultCurrency(?int $companyId = null): string
    {
        $setting = static::resolveForCompany($companyId);

        return strtoupper(trim($setting->default_currency ?: 'AED'));
    }

    /**
     * Get the current default country across HRMS.
     */
    public static function getDefaultCountry(?int $companyId = null): string
    {
        $setting = static::resolveForCompany($companyId);

        return trim($setting->country ?: 'United Arab Emirates');
    }
}
