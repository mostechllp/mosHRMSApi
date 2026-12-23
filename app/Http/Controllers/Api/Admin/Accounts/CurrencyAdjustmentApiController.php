<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsCurrencyAdjustment;
use App\Models\AccountsCustomer;
use App\Models\AccountsTransactionLock;
use App\Models\AccountsVendor;
use App\Models\RegionalSetting;
use App\Services\CurrencyConversionService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CurrencyAdjustmentApiController extends ApiController
{
    private const BASE_CURRENCY = 'INR';

    /**
     * Default foreign currencies supported against base currency (INR).
     */
    private const DEFAULT_CURRENCIES = [
        ['code' => 'AED', 'label' => 'AED- UAE Dirham',    'default_rate' => 25.870544],
        ['code' => 'USD', 'label' => 'USD- US Dollar',     'default_rate' => 84.500000],
        ['code' => 'EUR', 'label' => 'EUR- Euro',          'default_rate' => 91.200000],
        ['code' => 'GBP', 'label' => 'GBP- British Pound', 'default_rate' => 107.400000],
        ['code' => 'SAR', 'label' => 'SAR- Saudi Riyal',   'default_rate' => 22.500000],
        ['code' => 'QAR', 'label' => 'QAR- Qatari Riyal',  'default_rate' => 23.200000],
    ];

    /**
     * Display a listing of currency adjustments.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'period'   => 'nullable|in:all,today,this_week,this_month,this_quarter,this_year',
            'per_page' => 'nullable|integer|min:1|max:200',
        ]);

        $query = AccountsCurrencyAdjustment::query()
            ->latest('adjustment_date')
            ->latest('id');

        $user = auth('api')->user();
        if ($user && $user->company_id) {
            $query->where(function ($q) use ($user) {
                $q->where('company_id', $user->company_id)
                    ->orWhereNull('company_id');
            });
        }

        if ($request->filled('period') && $request->period !== 'all') {
            $now = Carbon::now();
            match ($request->period) {
                'today'        => $query->whereDate('adjustment_date', $now->toDateString()),
                'this_week'    => $query->whereBetween('adjustment_date', [$now->copy()->startOfWeek()->toDateString(), $now->copy()->endOfWeek()->toDateString()]),
                'this_month'   => $query->whereBetween('adjustment_date', [$now->copy()->startOfMonth()->toDateString(), $now->copy()->endOfMonth()->toDateString()]),
                'this_quarter' => $query->whereBetween('adjustment_date', [$now->copy()->startOfQuarter()->toDateString(), $now->copy()->endOfQuarter()->toDateString()]),
                'this_year'    => $query->whereBetween('adjustment_date', [$now->copy()->startOfYear()->toDateString(), $now->copy()->endOfYear()->toDateString()]),
                default        => null,
            };
        }

        $perPage = max(1, (int) $request->input('per_page', 20));

        return $this->success($query->paginate($perPage));
    }

    /**
     * Dropdown options & last recorded exchange rate per foreign currency.
     */
    public function formOptions(): JsonResponse
    {
        $user = auth('api')->user();

        $latestRates = AccountsCurrencyAdjustment::query()
            ->when($user && $user->company_id, function ($query) use ($user) {
                $query->where(function ($q) use ($user) {
                    $q->where('company_id', $user->company_id)
                        ->orWhereNull('company_id');
                });
            })
            ->latest('adjustment_date')
            ->latest('id')
            ->get()
            ->unique('currency_code')
            ->keyBy('currency_code');

        $currencies = array_map(function ($curr) use ($latestRates) {
            $last = $latestRates->get($curr['code']);
            return [
                'code'          => $curr['code'],
                'label'         => $curr['label'],
                'exchange_rate' => $last ? (float) $last->exchange_rate : $curr['default_rate'],
            ];
        }, self::DEFAULT_CURRENCIES);

        $baseCurrency = RegionalSetting::getDefaultCurrency($user?->company_id);

        return $this->success([
            'base_currency' => $baseCurrency,
            'currencies'    => $currencies,
        ]);
    }

    /**
     * Record a base currency adjustment.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'currency_code'   => ['nullable', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/'],
            'currency_name'   => ['required', 'string', 'max:100'],
            'adjustment_date' => ['required', 'date'],
            'exchange_rate'   => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'notes'           => ['required', 'string', 'min:1', 'max:500'],
        ], [
            'currency_code.regex' => 'Currency code must be a valid 3-letter ISO code (e.g. AED, USD).',
            'exchange_rate.gt'    => 'Exchange rate must be greater than 0.',
            'notes.required'      => 'Notes are required to record a currency adjustment.',
            'notes.max'           => 'Notes may not be greater than 500 characters.',
        ]);

        $currencyCode = strtoupper(trim(
            $validated['currency_code'] ?: explode('-', $validated['currency_name'])[0]
        ));

        if (!preg_match('/^[A-Z]{3}$/', $currencyCode)) {
            return $this->error('Currency code must be a valid 3-letter ISO code.', 422);
        }

        $user = auth('api')->user();
        $baseCurrency = RegionalSetting::getDefaultCurrency($user?->company_id);

        if ($currencyCode === $baseCurrency) {
            return $this->error(
                'Cannot create a base currency adjustment for the base currency (' . $baseCurrency . ').',
                422
            );
        }

        $newRate = (float) $validated['exchange_rate'];

        $netGainLoss = $this->calculateGainLoss(
            $user?->company_id,
            $currencyCode,
            $validated['adjustment_date'],
            $newRate
        );

        if ($lockError = AccountsTransactionLock::lockMessageForDate($user?->company_id, 'accountant', $validated['adjustment_date'])) {
            return $this->error($lockError, 422);
        }

        $adjustment = AccountsCurrencyAdjustment::create([
            'company_id'      => $user?->company_id,
            'adjustment_date' => $validated['adjustment_date'],
            'base_currency'   => $baseCurrency,
            'currency_code'   => $currencyCode,
            'currency_name'   => trim($validated['currency_name']),
            'exchange_rate'   => $newRate,
            'gain_loss'       => $netGainLoss,
            'notes'           => trim($validated['notes']),
            'created_by'      => $user?->id,
        ]);

        return $this->success(
            $adjustment,
            'Base currency adjustment recorded successfully',
            201
        );
    }

    /**
     * Delete (soft-delete) a currency adjustment.
     */
    public function destroy($id): JsonResponse
    {
        $adjustment = $this->findScopedAdjustment($id);
        if (!$adjustment) {
            return $this->error('Currency adjustment not found', 404);
        }

        if ($adjustment->adjustment_date && ($lockError = AccountsTransactionLock::lockMessageForDate(auth('api')->user()?->company_id, 'accountant', $adjustment->adjustment_date->toDateString()))) {
            return $this->error($lockError, 422);
        }

        $adjustment->delete();

        return $this->success(null, 'Currency adjustment deleted successfully');
    }

    // =========================================================================
    // ── Private Helpers ──────────────────────────────────────────────────────
    // =========================================================================

    private function findScopedAdjustment($id): ?AccountsCurrencyAdjustment
    {
        $user = auth('api')->user();

        return AccountsCurrencyAdjustment::query()
            ->when($user && $user->company_id, function ($query) use ($user) {
                $query->where(function ($q) use ($user) {
                    $q->where('company_id', $user->company_id)
                        ->orWhereNull('company_id');
                });
            })
            ->find($id);
    }

    /**
     * Calculate net unrealized Gain/Loss for open foreign-currency accounts
     * (Accounts Receivable from accounts_customers + Accounts Payable from accounts_vendors).
     */
    private function calculateGainLoss(?int $companyId, string $currencyCode, string $date, float $newRate): float
    {
        $previous = AccountsCurrencyAdjustment::query()
            ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
            ->where('currency_code', $currencyCode)
            ->whereDate('adjustment_date', '<=', $date)
            ->latest('adjustment_date')
            ->latest('id')
            ->first();

        $baseCurrency = RegionalSetting::getDefaultCurrency($companyId);
        $defaultRate = (float) (app(CurrencyConversionService::class)->getExchangeRate($currencyCode, $baseCurrency)['rate'] ?? $newRate);
        $prevRate = $previous ? (float) $previous->exchange_rate : $defaultRate;

        // Foreign-currency Accounts Receivable from accounts_customers
        $arForeignBalance = (float) AccountsCustomer::query()
            ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
            ->where('base_currency', $currencyCode)
            ->where('status', 'active')
            ->sum('opening_balance');

        // Foreign-currency Accounts Payable from accounts_vendors
        $apForeignBalance = (float) AccountsVendor::query()
            ->when($companyId, fn ($q) => $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id')))
            ->where('currency', $currencyCode)
            ->where('status', 'active')
            ->sum('opening_balance');

        $netGainLoss = 0.0;

        if (abs($arForeignBalance) > 0) {
            $netGainLoss += round(($arForeignBalance * $newRate) - ($arForeignBalance * $prevRate), 2);
        }

        if (abs($apForeignBalance) > 0) {
            $netGainLoss += round(($apForeignBalance * $prevRate) - ($apForeignBalance * $newRate), 2);
        }

        return round($netGainLoss, 2);
    }
}
