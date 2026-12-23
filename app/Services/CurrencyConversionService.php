<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeSalaryComponent;
use App\Models\OffboardingSettlement;
use App\Models\OnboardingEmployee;
use App\Models\Payroll;
use App\Models\Project;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class CurrencyConversionService
{
    /**
     * Frankfurter API base URL (free, no API key required, ECB rates).
     */
    public const FRANKFURTER_URL = 'https://api.frankfurter.app/latest';

    /**
     * Free Open Exchange Rates fallback for non-ECB currencies (AED, SAR, PKR, etc.).
     */
    public const OPEN_ER_API_URL = 'https://open.er-api.com/v6/latest';

    /**
     * Currencies supported directly by Frankfurter (European Central Bank feed).
     */
    private const FRANKFURTER_SUPPORTED = [
        'AUD', 'BGN', 'BRL', 'CAD', 'CHF', 'CNY', 'CZK', 'DKK', 'EUR',
        'GBP', 'HKD', 'HUF', 'IDR', 'ILS', 'INR', 'ISK', 'JPY', 'KRW',
        'MXN', 'MYR', 'NOK', 'NZD', 'PHP', 'PLN', 'RON', 'SEK', 'SGD',
        'THB', 'TRY', 'USD', 'ZAR',
    ];

    /**
     * Offline USD cross-rates fallback (1 USD = X currency) used only if HTTP calls fail.
     */
    private const STATIC_USD_RATES = [
        'USD' => 1.0,
        'AED' => 3.6725,
        'INR' => 84.50,
        'SAR' => 3.75,
        'QAR' => 3.64,
        'OMR' => 0.3845,
        'KWD' => 0.307,
        'BHD' => 0.376,
        'EUR' => 0.92,
        'GBP' => 0.79,
        'CAD' => 1.39,
        'AUD' => 1.53,
        'SGD' => 1.34,
        'PHP' => 58.50,
        'PKR' => 278.00,
        'BDT' => 119.50,
        'LKR' => 295.00,
        'NPR' => 135.20,
        'EGP' => 49.50,
        'JPY' => 154.00,
        'CNY' => 7.24,
        'MYR' => 4.45,
        'IDR' => 15850.00,
        'THB' => 34.50,
        'CHF' => 0.88,
        'NZD' => 1.69,
        'ZAR' => 18.10,
    ];

    /**
     * Supported currency catalog.
     */
    public function getSupportedCurrencies(): array
    {
        return [
            ['code' => 'AED', 'name' => 'United Arab Emirates Dirham', 'symbol' => 'AED ', 'preview_prefix' => 'AED'],
            ['code' => 'INR', 'name' => 'Indian Rupee', 'symbol' => '₹', 'preview_prefix' => '₹'],
            ['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'preview_prefix' => 'USD'],
            ['code' => 'EUR', 'name' => 'Euro', 'symbol' => '€', 'preview_prefix' => 'EUR'],
            ['code' => 'GBP', 'name' => 'British Pound', 'symbol' => '£', 'preview_prefix' => 'GBP'],
            ['code' => 'SAR', 'name' => 'Saudi Riyal', 'symbol' => 'SAR ', 'preview_prefix' => 'SAR'],
            ['code' => 'QAR', 'name' => 'Qatari Riyal', 'symbol' => 'QAR ', 'preview_prefix' => 'QAR'],
            ['code' => 'OMR', 'name' => 'Omani Rial', 'symbol' => 'OMR ', 'preview_prefix' => 'OMR'],
            ['code' => 'KWD', 'name' => 'Kuwaiti Dinar', 'symbol' => 'KWD ', 'preview_prefix' => 'KWD'],
            ['code' => 'BHD', 'name' => 'Bahraini Dinar', 'symbol' => 'BHD ', 'preview_prefix' => 'BHD'],
            ['code' => 'SGD', 'name' => 'Singapore Dollar', 'symbol' => 'S$', 'preview_prefix' => 'SGD'],
            ['code' => 'CAD', 'name' => 'Canadian Dollar', 'symbol' => 'C$', 'preview_prefix' => 'CAD'],
            ['code' => 'AUD', 'name' => 'Australian Dollar', 'symbol' => 'A$', 'preview_prefix' => 'AUD'],
            ['code' => 'PHP', 'name' => 'Philippine Peso', 'symbol' => '₱', 'preview_prefix' => 'PHP'],
            ['code' => 'PKR', 'name' => 'Pakistani Rupee', 'symbol' => 'PKR ', 'preview_prefix' => 'PKR'],
            ['code' => 'BDT', 'name' => 'Bangladeshi Taka', 'symbol' => '৳', 'preview_prefix' => 'BDT'],
            ['code' => 'LKR', 'name' => 'Sri Lankan Rupee', 'symbol' => 'LKR ', 'preview_prefix' => 'LKR'],
            ['code' => 'NPR', 'name' => 'Nepalese Rupee', 'symbol' => 'NPR ', 'preview_prefix' => 'NPR'],
            ['code' => 'EGP', 'name' => 'Egyptian Pound', 'symbol' => 'EGP ', 'preview_prefix' => 'EGP'],
            ['code' => 'JPY', 'name' => 'Japanese Yen', 'symbol' => '¥', 'preview_prefix' => 'JPY'],
            ['code' => 'CNY', 'name' => 'Chinese Yuan', 'symbol' => '¥', 'preview_prefix' => 'CNY'],
            ['code' => 'MYR', 'name' => 'Malaysian Ringgit', 'symbol' => 'RM ', 'preview_prefix' => 'MYR'],
            ['code' => 'IDR', 'name' => 'Indonesian Rupiah', 'symbol' => 'Rp ', 'preview_prefix' => 'IDR'],
            ['code' => 'THB', 'name' => 'Thai Baht', 'symbol' => '฿', 'preview_prefix' => 'THB'],
            ['code' => 'CHF', 'name' => 'Swiss Franc', 'symbol' => 'CHF ', 'preview_prefix' => 'CHF'],
            ['code' => 'NZD', 'name' => 'New Zealand Dollar', 'symbol' => 'NZ$', 'preview_prefix' => 'NZD'],
            ['code' => 'ZAR', 'name' => 'South African Rand', 'symbol' => 'R ', 'preview_prefix' => 'ZAR'],
        ];
    }

    /**
     * Supported countries paired with suggested default currency.
     */
    public function getSupportedCountries(): array
    {
        return [
            ['name' => 'United Arab Emirates', 'code' => 'AE', 'default_currency' => 'AED'],
            ['name' => 'India', 'code' => 'IN', 'default_currency' => 'INR'],
            ['name' => 'Saudi Arabia', 'code' => 'SA', 'default_currency' => 'SAR'],
            ['name' => 'Qatar', 'code' => 'QA', 'default_currency' => 'QAR'],
            ['name' => 'Oman', 'code' => 'OM', 'default_currency' => 'OMR'],
            ['name' => 'Kuwait', 'code' => 'KW', 'default_currency' => 'KWD'],
            ['name' => 'Bahrain', 'code' => 'BH', 'default_currency' => 'BHD'],
            ['name' => 'United States', 'code' => 'US', 'default_currency' => 'USD'],
            ['name' => 'United Kingdom', 'code' => 'GB', 'default_currency' => 'GBP'],
            ['name' => 'Singapore', 'code' => 'SG', 'default_currency' => 'SGD'],
            ['name' => 'Canada', 'code' => 'CA', 'default_currency' => 'CAD'],
            ['name' => 'Australia', 'code' => 'AU', 'default_currency' => 'AUD'],
            ['name' => 'Germany', 'code' => 'DE', 'default_currency' => 'EUR'],
            ['name' => 'France', 'code' => 'FR', 'default_currency' => 'EUR'],
            ['name' => 'Philippines', 'code' => 'PH', 'default_currency' => 'PHP'],
            ['name' => 'Pakistan', 'code' => 'PK', 'default_currency' => 'PKR'],
            ['name' => 'Bangladesh', 'code' => 'BD', 'default_currency' => 'BDT'],
            ['name' => 'Sri Lanka', 'code' => 'LK', 'default_currency' => 'LKR'],
            ['name' => 'Nepal', 'code' => 'NP', 'default_currency' => 'NPR'],
            ['name' => 'Egypt', 'code' => 'EG', 'default_currency' => 'EGP'],
            ['name' => 'Malaysia', 'code' => 'MY', 'default_currency' => 'MYR'],
            ['name' => 'Indonesia', 'code' => 'ID', 'default_currency' => 'IDR'],
            ['name' => 'Japan', 'code' => 'JP', 'default_currency' => 'JPY'],
            ['name' => 'China', 'code' => 'CN', 'default_currency' => 'CNY'],
            ['name' => 'South Africa', 'code' => 'ZA', 'default_currency' => 'ZAR'],
            ['name' => 'Switzerland', 'code' => 'CH', 'default_currency' => 'CHF'],
            ['name' => 'New Zealand', 'code' => 'NZ', 'default_currency' => 'NZD'],
        ];
    }

    /**
     * Return a human-friendly currency symbol/prefix for PDFs & UI.
     */
    public static function getSymbol(string $currency): string
    {
        $code = strtoupper(trim($currency));

        return match ($code) {
            'INR' => '₹',
            'USD' => '$',
            'EUR' => '€',
            'GBP' => '£',
            'JPY', 'CNY' => '¥',
            'PHP' => '₱',
            'BDT' => '৳',
            'THB' => '฿',
            'SGD' => 'S$',
            'CAD' => 'C$',
            'AUD' => 'A$',
            'NZD' => 'NZ$',
            default => $code . ' ',
        };
    }

    /**
     * Format preview string matching the Regional Settings UI ("AED 123,456.50").
     */
    public function formatPreview(string $currency, float $amount = 123456.50): string
    {
        $code = strtoupper(trim($currency));

        return $code . ' ' . number_format($amount, 2);
    }

    /**
     * Fetch live exchange rate from Frankfurter API first, with free Open ER-API fallback
     * for non-ECB currencies (such as AED, SAR, QAR, KWD, OMR, BHD, PKR), and static fallback offline.
     *
     * @return array{rate: float, source: string, date: string|null}
     */
    public function getExchangeRate(string $from, string $to, bool $fresh = false): array
    {
        $from = strtoupper(trim($from));
        $to = strtoupper(trim($to));

        if ($from === '' || $to === '' || $from === $to) {
            return [
                'rate'   => 1.0,
                'source' => 'identity',
                'date'   => now()->toDateString(),
            ];
        }

        $cacheKey = "hrms_fx_rate_{$from}_{$to}";
        if ($fresh) {
            Cache::forget($cacheKey);
        }

        return Cache::remember($cacheKey, now()->addMinutes(30), function () use ($from, $to) {
            // 1. Primary: Frankfurter API (supports ECB currencies directly)
            if (in_array($from, self::FRANKFURTER_SUPPORTED, true) && in_array($to, self::FRANKFURTER_SUPPORTED, true)) {
                $frankfurter = $this->fetchFromFrankfurter($from, $to);
                if ($frankfurter !== null) {
                    return $frankfurter;
                }
            }

            // 2. Fallback: ExchangeRate-API Open Endpoint (free, no key, supports AED/SAR/INR/USD/etc.)
            $openEr = $this->fetchFromOpenErApi($from, $to);
            if ($openEr !== null) {
                return $openEr;
            }

            // 3. Hybrid USD Pivot through Frankfurter if direct Open ER-API failed
            if (!in_array($from, self::FRANKFURTER_SUPPORTED, true) || !in_array($to, self::FRANKFURTER_SUPPORTED, true)) {
                $frankfurterPivot = $this->fetchViaFrankfurterUsdPivot($from, $to);
                if ($frankfurterPivot !== null) {
                    return $frankfurterPivot;
                }
            }

            // 4. Offline static cross-rate fallback
            return $this->getStaticFallbackRate($from, $to);
        });
    }

    /**
     * Query Frankfurter API directly: GET https://api.frankfurter.app/latest?from=USD&to=INR
     */
    private function fetchFromFrankfurter(string $from, string $to): ?array
    {
        try {
            $response = Http::timeout(6)
                ->acceptJson()
                ->get(self::FRANKFURTER_URL, [
                    'from' => $from,
                    'to'   => $to,
                ]);

            if ($response->successful()) {
                $data = $response->json();
                if (isset($data['rates'][$to]) && (float) $data['rates'][$to] > 0) {
                    return [
                        'rate'   => (float) $data['rates'][$to],
                        'source' => 'frankfurter',
                        'date'   => $data['date'] ?? now()->toDateString(),
                    ];
                }
            }
        } catch (\Throwable $e) {
            Log::warning("Frankfurter API rate lookup failed ({$from}->{$to}): " . $e->getMessage());
        }

        return null;
    }

    /**
     * Query open.er-api.com (free, no key) for currencies not covered by Frankfurter/ECB (like AED, SAR).
     */
    private function fetchFromOpenErApi(string $from, string $to): ?array
    {
        try {
            $response = Http::timeout(6)
                ->acceptJson()
                ->get(self::OPEN_ER_API_URL . '/' . urlencode($from));

            if ($response->successful()) {
                $data = $response->json();
                if (($data['result'] ?? '') === 'success' && isset($data['rates'][$to]) && (float) $data['rates'][$to] > 0) {
                    return [
                        'rate'   => (float) $data['rates'][$to],
                        'source' => 'open_er_api',
                        'date'   => isset($data['time_last_update_unix'])
                            ? gmdate('Y-m-d', (int) $data['time_last_update_unix'])
                            : now()->toDateString(),
                    ];
                }
            }
        } catch (\Throwable $e) {
            Log::warning("Open ER-API rate lookup failed ({$from}->{$to}): " . $e->getMessage());
        }

        return null;
    }

    /**
     * Convert via USD using Frankfurter for ECB legs and fixed pegs/static table for non-ECB legs.
     */
    private function fetchViaFrankfurterUsdPivot(string $from, string $to): ?array
    {
        try {
            $usdFrom = in_array($from, self::FRANKFURTER_SUPPORTED, true)
                ? ($this->fetchFromFrankfurter('USD', $from)['rate'] ?? null)
                : (self::STATIC_USD_RATES[$from] ?? null);

            $usdTo = in_array($to, self::FRANKFURTER_SUPPORTED, true)
                ? ($this->fetchFromFrankfurter('USD', $to)['rate'] ?? null)
                : (self::STATIC_USD_RATES[$to] ?? null);

            if ($usdFrom && $usdTo && $usdFrom > 0) {
                return [
                    'rate'   => round($usdTo / $usdFrom, 8),
                    'source' => 'frankfurter_pivot',
                    'date'   => now()->toDateString(),
                ];
            }
        } catch (\Throwable $e) {
            Log::warning("Frankfurter USD pivot failed ({$from}->{$to}): " . $e->getMessage());
        }

        return null;
    }

    /**
     * Static fallback cross-rate computation when external APIs are unreachable.
     */
    private function getStaticFallbackRate(string $from, string $to): array
    {
        $fromUsd = self::STATIC_USD_RATES[$from] ?? null;
        $toUsd = self::STATIC_USD_RATES[$to] ?? null;

        $rate = ($fromUsd && $toUsd && $fromUsd > 0)
            ? round($toUsd / $fromUsd, 8)
            : 1.0;

        return [
            'rate'   => $rate,
            'source' => ($fromUsd && $toUsd) ? 'static_fallback' : 'identity_fallback',
            'date'   => now()->toDateString(),
        ];
    }

    /**
     * Convert all monetary amounts and currency fields across HRMS when the default currency changes.
     */
    public function convertAllHrmsData(
        string $fromCurrency,
        string $toCurrency,
        ?int $companyId = null,
        ?float $overrideRate = null
    ): array {
        $fromCurrency = strtoupper(trim($fromCurrency));
        $toCurrency = strtoupper(trim($toCurrency));

        $primaryRateInfo = $overrideRate !== null && $overrideRate > 0
            ? ['rate' => $overrideRate, 'source' => 'manual_override', 'date' => now()->toDateString()]
            : $this->getExchangeRate($fromCurrency, $toCurrency, true);

        $rateCache = [
            $fromCurrency => $primaryRateInfo,
        ];

        $resolveRateFor = function (?string $rowCurrency) use ($fromCurrency, $toCurrency, &$rateCache): array {
            $sourceCurr = strtoupper(trim((string) ($rowCurrency ?: $fromCurrency)));
            if ($sourceCurr === '') {
                $sourceCurr = $fromCurrency;
            }
            if ($sourceCurr === $toCurrency) {
                return ['rate' => 1.0, 'source' => 'identity', 'date' => now()->toDateString()];
            }
            if (!isset($rateCache[$sourceCurr])) {
                $rateCache[$sourceCurr] = $this->getExchangeRate($sourceCurr, $toCurrency);
            }
            return $rateCache[$sourceCurr];
        };

        $counts = [
            'employees'                  => 0,
            'employee_salary_components' => 0,
            'employee_project_rates'     => 0,
            'projects'                   => 0,
            'payrolls'                   => 0,
            'offboarding_settlements'    => 0,
            'onboarding_employees'       => 0,
        ];

        DB::transaction(function () use ($fromCurrency, $toCurrency, $companyId, $resolveRateFor, $primaryRateInfo, &$counts) {
            // 1. Employees (hourly_rate + currency) & EmployeeSalaryComponent (value)
            $employeeQuery = Employee::query();
            if ($companyId) {
                $employeeQuery->whereHas('user', fn ($q) => $q->where('company_id', $companyId));
            }
            $employees = $employeeQuery->get();
            $scopedEmployeeIds = $employees->pluck('id')->all();

            foreach ($employees as $employee) {
                $empCurrency = strtoupper(trim((string) ($employee->currency ?: $fromCurrency)));
                $rateInfo = $resolveRateFor($empCurrency);
                $rate = (float) $rateInfo['rate'];

                $needsCurrencyUpdate = $empCurrency !== $toCurrency || empty($employee->currency);
                if ($needsCurrencyUpdate) {
                    $updateData = ['currency' => $toCurrency];
                    if ($employee->hourly_rate !== null && $empCurrency !== $toCurrency) {
                        $updateData['hourly_rate'] = round((float) $employee->hourly_rate * $rate, 2);
                    }
                    $employee->update($updateData);
                    $counts['employees']++;

                    if ($empCurrency !== $toCurrency) {
                        $components = EmployeeSalaryComponent::where('employee_id', $employee->id)->get();
                        foreach ($components as $component) {
                            $component->value = round((float) $component->value * $rate, 2);
                            $component->save();
                            $counts['employee_salary_components']++;
                        }
                    }
                }
            }

            // 2. Projects (budget) & employee_project pivot (hourly_rate)
            if ($fromCurrency !== $toCurrency) {
                $defaultRate = (float) $primaryRateInfo['rate'];

                if (Schema::hasTable('projects') && Schema::hasColumn('projects', 'budget')) {
                    $projectQuery = Project::whereNotNull('budget');
                    if ($companyId && Schema::hasColumn('projects', 'company_id')) {
                        $projectQuery->where('company_id', $companyId);
                    }
                    foreach ($projectQuery->get() as $project) {
                        $project->budget = round((float) $project->budget * $defaultRate, 2);
                        $project->save();
                        $counts['projects']++;
                    }
                }

                if (Schema::hasTable('employee_project') && Schema::hasColumn('employee_project', 'hourly_rate')) {
                    $pivotQuery = DB::table('employee_project')->whereNotNull('hourly_rate');
                    if ($companyId && !empty($scopedEmployeeIds)) {
                        $pivotQuery->whereIn('employee_id', $scopedEmployeeIds);
                    } elseif ($companyId && empty($scopedEmployeeIds)) {
                        $pivotQuery->whereRaw('1 = 0');
                    }

                    foreach ($pivotQuery->get() as $pivot) {
                        DB::table('employee_project')
                            ->where('id', $pivot->id)
                            ->update([
                                'hourly_rate' => round((float) $pivot->hourly_rate * $defaultRate, 2),
                            ]);
                        $counts['employee_project_rates']++;
                    }
                }
            }

            // 3. Payrolls (columns + nested JSON breakdown)
            $payrollQuery = Payroll::query();
            if ($companyId) {
                $payrollQuery->whereHas('employee.user', fn ($q) => $q->where('company_id', $companyId));
            }
            foreach ($payrollQuery->get() as $payroll) {
                $payrollCurrency = strtoupper(trim((string) ($payroll->currency ?: $fromCurrency)));
                if ($payrollCurrency === $toCurrency && !empty($payroll->currency)) {
                    continue;
                }

                $rate = (float) ($resolveRateFor($payrollCurrency)['rate']);

                $payroll->gross_salary = $payroll->gross_salary !== null ? round((float) $payroll->gross_salary * $rate, 2) : null;
                $payroll->overtime = $payroll->overtime !== null ? round((float) $payroll->overtime * $rate, 2) : null;
                $payroll->deductions = $payroll->deductions !== null ? round((float) $payroll->deductions * $rate, 2) : null;
                $payroll->net_pay = $payroll->net_pay !== null ? round((float) $payroll->net_pay * $rate, 2) : null;
                $payroll->currency = $toCurrency;

                if (is_array($payroll->data)) {
                    $payroll->data = $this->convertPayrollJsonData($payroll->data, $toCurrency, $rate);
                }

                $payroll->save();
                $counts['payrolls']++;
            }

            // 4. Offboarding settlements
            if ($fromCurrency !== $toCurrency && Schema::hasTable('offboarding_settlements')) {
                $settlementQuery = OffboardingSettlement::with('offboarding.employee');
                if ($companyId) {
                    $settlementQuery->whereHas('offboarding.employee.user', fn ($q) => $q->where('company_id', $companyId));
                }

                $defaultRate = (float) $primaryRateInfo['rate'];
                foreach ($settlementQuery->get() as $settlement) {
                    $settlement->total_payable = round((float) ($settlement->total_payable ?? 0) * $defaultRate, 2);
                    $settlement->total_deductions = round((float) ($settlement->total_deductions ?? 0) * $defaultRate, 2);
                    $settlement->net_payable = round((float) ($settlement->net_payable ?? 0) * $defaultRate, 2);

                    if (is_array($settlement->deductions)) {
                        $convertedDeductions = [];
                        foreach ($settlement->deductions as $ded) {
                            if (is_array($ded) && isset($ded['amount']) && is_numeric($ded['amount'])) {
                                $ded['amount'] = round((float) $ded['amount'] * $defaultRate, 2);
                            }
                            $convertedDeductions[] = $ded;
                        }
                        $settlement->deductions = $convertedDeductions;
                    }

                    $settlement->save();
                    $counts['offboarding_settlements']++;
                }
            }

            // 5. Onboarding Employees (salary_data JSON)
            if (Schema::hasTable('onboarding_employees')) {
                $onboardingQuery = OnboardingEmployee::whereNotNull('salary_data');
                if ($companyId) {
                    $onboardingQuery->whereHas('employee.user', fn ($q) => $q->where('company_id', $companyId));
                }

                foreach ($onboardingQuery->get() as $onboarding) {
                    $salaryData = $onboarding->salary_data;
                    if (!is_array($salaryData)) {
                        continue;
                    }

                    $curr = strtoupper(trim((string) ($salaryData['currency'] ?? $fromCurrency)));
                    if ($curr === $toCurrency) {
                        continue;
                    }

                    $rate = (float) ($resolveRateFor($curr)['rate']);
                    $onboarding->salary_data = $this->convertOnboardingSalaryJson($salaryData, $toCurrency, $rate);
                    $onboarding->save();
                    $counts['onboarding_employees']++;
                }
            }
        });

        return [
            'from_currency'    => $fromCurrency,
            'to_currency'      => $toCurrency,
            'exchange_rate'    => (float) $primaryRateInfo['rate'],
            'rate_source'      => $primaryRateInfo['source'],
            'rate_date'        => $primaryRateInfo['date'],
            'converted_counts' => $counts,
        ];
    }

    /**
     * Convert monetary values and currency markers inside Payroll::data JSON steps.
     */
    private function convertPayrollJsonData(array $data, string $toCurrency, float $rate): array
    {
        $symbol = self::getSymbol($toCurrency);

        $convertComponents = static function (array $components) use ($rate): array {
            return array_map(static function ($comp) use ($rate) {
                if (!is_array($comp)) {
                    return $comp;
                }
                foreach (['amount', 'value', 'prorated_amount'] as $key) {
                    if (isset($comp[$key]) && is_numeric($comp[$key])) {
                        $comp[$key] = round((float) $comp[$key] * $rate, 2);
                    }
                }
                return $comp;
            }, $components);
        };

        foreach (['step_1', 'step_2'] as $stepKey) {
            if (!isset($data[$stepKey]) || !is_array($data[$stepKey])) {
                continue;
            }

            foreach (['total_earnings', 'total_deductions', 'gross_salary', 'net_salary', 'net_pay', 'final_net_pay'] as $key) {
                if (isset($data[$stepKey][$key]) && is_numeric($data[$stepKey][$key])) {
                    $data[$stepKey][$key] = round((float) $data[$stepKey][$key] * $rate, 2);
                }
            }

            if (isset($data[$stepKey]['salary_components']) && is_array($data[$stepKey]['salary_components'])) {
                $data[$stepKey]['salary_components'] = $convertComponents($data[$stepKey]['salary_components']);
            }

            if (isset($data[$stepKey]['location_breakdown']) && is_array($data[$stepKey]['location_breakdown'])) {
                foreach ($data[$stepKey]['location_breakdown'] as $idx => $loc) {
                    if (!is_array($loc)) {
                        continue;
                    }
                    if (isset($loc['subtotal']) && is_numeric($loc['subtotal'])) {
                        $loc['subtotal'] = round((float) $loc['subtotal'] * $rate, 2);
                    }
                    if (isset($loc['salary_components']) && is_array($loc['salary_components'])) {
                        $loc['salary_components'] = $convertComponents($loc['salary_components']);
                    }
                    $loc['currency'] = [
                        'code'   => $toCurrency,
                        'symbol' => trim($symbol),
                    ];
                    $data[$stepKey]['location_breakdown'][$idx] = $loc;
                }
            }
        }

        if (isset($data['step_3']) && is_array($data['step_3'])) {
            if (isset($data['step_3']['total_overtime_amount']) && is_numeric($data['step_3']['total_overtime_amount'])) {
                $data['step_3']['total_overtime_amount'] = round((float) $data['step_3']['total_overtime_amount'] * $rate, 2);
            }
            foreach (['overtime_details', 'days'] as $otKey) {
                if (isset($data['step_3'][$otKey]) && is_array($data['step_3'][$otKey])) {
                    foreach ($data['step_3'][$otKey] as $idx => $entry) {
                        if (!is_array($entry)) {
                            continue;
                        }
                        if (isset($entry['amount']) && is_numeric($entry['amount'])) {
                            $entry['amount'] = round((float) $entry['amount'] * $rate, 2);
                        }
                        if (isset($entry['currency'])) {
                            $entry['currency'] = $toCurrency;
                        }
                        $data['step_3'][$otKey][$idx] = $entry;
                    }
                }
            }
        }

        if (isset($data['step_4']) && is_array($data['step_4'])) {
            if (isset($data['step_4']['total_deductions']) && is_numeric($data['step_4']['total_deductions'])) {
                $data['step_4']['total_deductions'] = round((float) $data['step_4']['total_deductions'] * $rate, 2);
            }
            if (isset($data['step_4']['deductions']) && is_array($data['step_4']['deductions'])) {
                foreach ($data['step_4']['deductions'] as $idx => $ded) {
                    if (!is_array($ded)) {
                        continue;
                    }
                    if (isset($ded['amount']) && is_numeric($ded['amount'])) {
                        $ded['amount'] = round((float) $ded['amount'] * $rate, 2);
                    }
                    if (isset($ded['currency'])) {
                        $ded['currency'] = $toCurrency;
                    }
                    $data['step_4']['deductions'][$idx] = $ded;
                }
            }
        }

        foreach (['step_5', 'step_6'] as $stepKey) {
            if (!isset($data[$stepKey]) || !is_array($data[$stepKey])) {
                continue;
            }
            foreach (['gross_salary', 'net_pay', 'final_net_pay', 'net_salary', 'overtime', 'deductions', 'total_deductions'] as $key) {
                if (isset($data[$stepKey][$key]) && is_numeric($data[$stepKey][$key])) {
                    $data[$stepKey][$key] = round((float) $data[$stepKey][$key] * $rate, 2);
                }
            }
            if (isset($data[$stepKey]['currency'])) {
                $data[$stepKey]['currency'] = $toCurrency;
            }
        }

        return $data;
    }

    /**
     * Convert onboarding salary_data JSON blob recursively.
     */
    private function convertOnboardingSalaryJson(array $salaryData, string $toCurrency, float $rate): array
    {
        $numericKeys = ['value', 'amount', 'gross_salary', 'basic_salary', 'net_pay', 'total_salary'];

        $walker = function ($node) use (&$walker, $numericKeys, $toCurrency, $rate) {
            if (!is_array($node)) {
                return $node;
            }
            foreach ($node as $key => $val) {
                if (is_array($val)) {
                    $node[$key] = $walker($val);
                } elseif ($key === 'currency') {
                    $node[$key] = $toCurrency;
                } elseif (in_array($key, $numericKeys, true) && is_numeric($val)) {
                    $node[$key] = round((float) $val * $rate, 2);
                }
            }
            return $node;
        };

        $converted = $walker($salaryData);
        $converted['currency'] = $toCurrency;

        return $converted;
    }
}
