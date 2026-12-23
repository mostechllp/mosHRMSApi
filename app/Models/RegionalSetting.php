<?php

namespace App\Models;

use App\Services\CurrencyConversionService;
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
        if ($companyId === null) {
            try {
                $companyId = auth('api')->user()?->company_id ?? auth()->user()?->company_id;
            } catch (\Throwable $e) {
                $companyId = null;
            }
        }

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
     * Get the current default ISO currency code across the entire application.
     */
    public static function getDefaultCurrency(?int $companyId = null): string
    {
        $setting = static::resolveForCompany($companyId);

        return strtoupper(trim($setting->default_currency ?: 'AED'));
    }

    /**
     * Get the symbol/prefix for the active default currency.
     */
    public static function getDefaultCurrencySymbol(?int $companyId = null): string
    {
        return CurrencyConversionService::getSymbol(static::getDefaultCurrency($companyId));
    }

    /**
     * Get the symbol/prefix for a given currency code, falling back to the regional default.
     */
    public static function getCurrencySymbol(?string $currency = null, ?int $companyId = null): string
    {
        $code = strtoupper(trim((string) ($currency ?: static::getDefaultCurrency($companyId))));

        return CurrencyConversionService::getSymbol($code);
    }

    /**
     * Format a compact currency figure (e.g. "AED 1.2M" or "₹12.5L") using the given or regional default currency.
     */
    public static function formatCompactCurrency(float $val, ?string $currency = null, int $decimals = 2, ?int $companyId = null): string
    {
        $code = strtoupper(trim((string) ($currency ?: static::getDefaultCurrency($companyId))));
        $symbol = CurrencyConversionService::getSymbol($code);

        if ($code === 'INR') {
            if ($val >= 10000000) {
                return $symbol . number_format($val / 10000000, $decimals) . 'Cr';
            }
            if ($val >= 100000) {
                return $symbol . number_format($val / 100000, $decimals) . 'L';
            }
            if ($val >= 1000) {
                return $symbol . round($val / 1000) . 'K';
            }
            return $symbol . number_format($val, $decimals > 0 ? 2 : 0);
        }

        if ($val >= 1000000000) {
            return $symbol . number_format($val / 1000000000, $decimals) . 'B';
        }
        if ($val >= 1000000) {
            return $symbol . number_format($val / 1000000, $decimals) . 'M';
        }
        if ($val >= 1000) {
            return $symbol . round($val / 1000) . 'K';
        }

        return $symbol . number_format($val, $decimals > 0 ? 2 : 0);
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
