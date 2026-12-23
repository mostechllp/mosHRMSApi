<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Payroll;
use App\Models\RegionalSetting;
use App\Services\CurrencyConversionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RegionalSettingsApiController extends ApiController
{
    public function __construct(protected CurrencyConversionService $currencyService)
    {
    }

    /**
     * GET /api/settings/regional
     * Accessible to any authenticated user (`auth:api`).
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $setting = RegionalSetting::resolveForCompany($user?->company_id);

        $currency = strtoupper(trim((string) ($setting->default_currency ?: 'AED')));
        $country = trim((string) ($setting->country ?: 'United Arab Emirates'));

        return $this->success([
            'country' => $country,
            'default_currency' => $currency,
            'currency_symbol' => CurrencyConversionService::getSymbol($currency),
            'preview' => $this->currencyService->formatPreview($currency),
            'previous_currency' => $setting->previous_currency,
            'last_exchange_rate' => $setting->last_exchange_rate,
            'rate_source' => $setting->rate_source,
            'currency_updated_at' => optional($setting->currency_updated_at)->toIso8601String(),
            'countries' => $this->currencyService->getSupportedCountries(),
            'currencies' => $this->currencyService->getSupportedCurrencies(),
        ], 'Regional settings retrieved successfully.');
    }

    /**
     * GET /api/settings/regional/rate?from=INR&to=AED
     * Preview live exchange rate using Frankfurter API (+ fallback for non-ECB currencies).
     */
    public function rate(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentDefault = RegionalSetting::getDefaultCurrency($user?->company_id);

        $validated = $request->validate([
            'from' => 'nullable|string|min:3|max:10',
            'to' => 'required|string|min:3|max:10',
        ]);

        $from = strtoupper(trim((string) ($validated['from'] ?? $currentDefault)));
        $to = strtoupper(trim((string) $validated['to']));

        $rateInfo = $this->currencyService->getExchangeRate($from, $to, (bool) $request->boolean('fresh'));

        return $this->success([
            'from' => $from,
            'to' => $to,
            'rate' => $rateInfo['rate'],
            'source' => $rateInfo['source'],
            'date' => $rateInfo['date'],
            'sample_from' => $this->currencyService->formatPreview($from, 1000.00),
            'sample_to' => $this->currencyService->formatPreview($to, round(1000.00 * $rateInfo['rate'], 2)),
        ], 'Exchange rate fetched successfully.');
    }

    /**
     * POST /api/admin/settings/regional
     * Accessible to admins only. Saves country + default currency and converts existing HRMS amounts.
     */
    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$this->isAdminUser($user)) {
            return $this->error('Forbidden: Only administrators can update regional settings.', 403);
        }

        // Normalize alias `currency` -> `default_currency` if sent by frontend
        if (!$request->filled('default_currency') && $request->filled('currency')) {
            $request->merge(['default_currency' => $request->input('currency')]);
        }

        $validated = $request->validate([
            'country' => 'required|string|max:120',
            'default_currency' => 'required|string|min:3|max:10',
            'from_currency' => 'nullable|string|min:3|max:10',
            'exchange_rate' => 'nullable|numeric|gt:0',
            'convert_existing' => 'nullable|boolean',
        ]);

        $companyId = $user?->company_id;
        $newCountry = trim((string) $validated['country']);
        $newCurrency = strtoupper(trim((string) $validated['default_currency']));
        $convertExisting = array_key_exists('convert_existing', $validated)
            ? (bool) $validated['convert_existing']
            : true;

        $existingSetting = $companyId
            ? RegionalSetting::where('company_id', $companyId)->first()
            : RegionalSetting::whereNull('company_id')->first();

        if (!$existingSetting) {
            $existingSetting = RegionalSetting::first();
        }

        $previousCurrency = $this->resolvePreviousCurrency($validated['from_currency'] ?? null, $existingSetting, $companyId);
        $overrideRate = isset($validated['exchange_rate']) ? (float) $validated['exchange_rate'] : null;

        $conversionReport = [
            'converted' => false,
            'from_currency' => $previousCurrency,
            'to_currency' => $newCurrency,
            'exchange_rate' => 1.0,
            'rate_source' => 'identity',
            'rate_date' => now()->toDateString(),
            'converted_counts' => [],
        ];

        $hasMismatchedRows = $this->hasMismatchedHrmsCurrencies($newCurrency, $companyId);

        if ($convertExisting && ($previousCurrency !== $newCurrency || $hasMismatchedRows)) {
            $result = $this->currencyService->convertAllHrmsData(
                $previousCurrency,
                $newCurrency,
                $companyId,
                $overrideRate
            );

            $conversionReport = array_merge(['converted' => true], $result);
        } elseif ($previousCurrency !== $newCurrency) {
            $rateInfo = $overrideRate
                ? ['rate' => $overrideRate, 'source' => 'manual_override', 'date' => now()->toDateString()]
                : $this->currencyService->getExchangeRate($previousCurrency, $newCurrency, true);

            $conversionReport['exchange_rate'] = (float) $rateInfo['rate'];
            $conversionReport['rate_source'] = $rateInfo['source'];
            $conversionReport['rate_date'] = $rateInfo['date'];
        }

        $setting = $existingSetting ?: new RegionalSetting(['company_id' => $companyId]);
        $setting->country = $newCountry;
        $setting->default_currency = $newCurrency;

        if ($previousCurrency !== $newCurrency) {
            $setting->previous_currency = $previousCurrency;
            $setting->last_exchange_rate = $conversionReport['exchange_rate'];
            $setting->rate_source = $conversionReport['rate_source'];
            $setting->currency_updated_at = now();
        }
        $setting->updated_by = $user->id;
        $setting->save();

        // Keep global setting synced if an admin updates with null company_id or vice versa
        if ($companyId) {
            Company::where('id', $companyId)->update([
                'country' => $newCountry,
                'default_currency' => $newCurrency,
            ]);
        } else {
            Company::query()->update(['default_currency' => $newCurrency]);
        }

        return $this->success([
            'country' => $setting->country,
            'default_currency' => $setting->default_currency,
            'currency_symbol' => CurrencyConversionService::getSymbol($setting->default_currency),
            'preview' => $this->currencyService->formatPreview($setting->default_currency),
            'previous_currency' => $setting->previous_currency,
            'last_exchange_rate' => $setting->last_exchange_rate,
            'rate_source' => $setting->rate_source,
            'currency_updated_at' => optional($setting->currency_updated_at)->toIso8601String(),
            'conversion' => $conversionReport,
        ], 'Regional settings updated successfully.');
    }

    /**
     * Check whether the authenticated user holds an Administrator role or type.
     */
    private function isAdminUser($user): bool
    {
        if (!$user) {
            return false;
        }

        $type = strtolower(trim((string) ($user->type ?? '')));
        $roleName = strtolower(trim((string) ($user->role?->name ?? '')));

        return $type === 'admin' || in_array($roleName, ['admin', 'super admin', 'superadmin'], true);
    }

    /**
     * Determine the base currency prior to this save operation.
     */
    private function resolvePreviousCurrency(?string $requestedFrom, ?RegionalSetting $existing, ?int $companyId): string
    {
        if ($requestedFrom) {
            return strtoupper(trim($requestedFrom));
        }

        if ($existing && !empty($existing->default_currency)) {
            return strtoupper(trim($existing->default_currency));
        }

        // First-time save fallback: infer dominant existing HRMS currency if records exist
        $empCurrency = Employee::query()
            ->when($companyId, fn($q) => $q->whereHas('user', fn($u) => $u->where('company_id', $companyId)))
            ->whereNotNull('currency')
            ->where('currency', '!=', '')
            ->selectRaw('UPPER(currency) as curr, COUNT(*) as cnt')
            ->groupBy('curr')
            ->orderByDesc('cnt')
            ->value('curr');

        if ($empCurrency) {
            return strtoupper(trim((string) $empCurrency));
        }

        $payrollCurrency = Payroll::query()
            ->whereNotNull('currency')
            ->where('currency', '!=', '')
            ->selectRaw('UPPER(currency) as curr, COUNT(*) as cnt')
            ->groupBy('curr')
            ->orderByDesc('cnt')
            ->value('curr');

        return $payrollCurrency ? strtoupper(trim((string) $payrollCurrency)) : 'AED';
    }

    /**
     * Detect if any employee or payroll rows currently carry a currency other than $targetCurrency.
     */
    private function hasMismatchedHrmsCurrencies(string $targetCurrency, ?int $companyId): bool
    {
        $empMismatch = Employee::query()
            ->when($companyId, fn($q) => $q->whereHas('user', fn($u) => $u->where('company_id', $companyId)))
            ->whereNotNull('currency')
            ->where('currency', '!=', '')
            ->whereRaw('UPPER(currency) != ?', [$targetCurrency])
            ->exists();

        if ($empMismatch) {
            return true;
        }

        return Payroll::query()
            ->when($companyId, fn($q) => $q->whereHas('employee.user', fn($u) => $u->where('company_id', $companyId)))
            ->whereNotNull('currency')
            ->where('currency', '!=', '')
            ->whereRaw('UPPER(currency) != ?', [$targetCurrency])
            ->exists();
    }
}
