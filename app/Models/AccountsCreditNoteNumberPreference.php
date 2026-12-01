<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AccountsCreditNoteNumberPreference extends Model
{
    public const PADDING_LENGTH = 6;
    public const DEFAULT_PREFIX = 'CN-';

    protected $table = 'accounts_credit_note_number_preferences';

    protected $fillable = [
        'company_id',
        'is_auto_generate',
        'prefix',
        'next_number',
        'restart_fiscal_year',
        'fiscal_year_start_month',
        'last_fiscal_year',
        'updated_by',
    ];

    protected $casts = [
        'is_auto_generate'        => 'boolean',
        'next_number'             => 'integer',
        'restart_fiscal_year'     => 'boolean',
        'fiscal_year_start_month' => 'integer',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Format a numeric sequence as e.g. CN-000001.
     */
    public function formatNumber(?int $number = null): string
    {
        $seq = $number ?? (int) $this->next_number;
        $prefix = $this->prefix ?? self::DEFAULT_PREFIX;

        return $prefix . str_pad((string) max(1, $seq), self::PADDING_LENGTH, '0', STR_PAD_LEFT);
    }

    /**
     * Format just the padded sequence (e.g. 000001) for UI inputs.
     */
    public function formattedNextSequence(): string
    {
        return str_pad((string) max(1, (int) $this->next_number), self::PADDING_LENGTH, '0', STR_PAD_LEFT);
    }

    /**
     * Determine the current fiscal year label (e.g. "2026-2027" for April start).
     */
    public function currentFiscalYearLabel(?Carbon $date = null): string
    {
        $date = $date ?? now();
        $startMonth = max(1, min(12, (int) ($this->fiscal_year_start_month ?: 4)));

        if ($startMonth === 1) {
            return (string) $date->year;
        }

        $startYear = $date->month >= $startMonth ? $date->year : ($date->year - 1);
        return $startYear . '-' . ($startYear + 1);
    }

    /**
     * Ensure a preference row exists for a company without race-condition failures.
     */
    public static function getOrCreateForCompany(?int $companyId): self
    {
        $query = $companyId === null
            ? static::whereNull('company_id')
            : static::where('company_id', $companyId);

        $existing = $query->first();
        if ($existing) {
            return $existing;
        }

        if ($companyId === null) {
            return static::firstOrCreate(
                ['company_id' => null],
                [
                    'is_auto_generate'        => true,
                    'prefix'                  => self::DEFAULT_PREFIX,
                    'next_number'             => 1,
                    'restart_fiscal_year'     => false,
                    'fiscal_year_start_month' => 4,
                    'last_fiscal_year'        => null,
                ]
            );
        }

        DB::table('accounts_credit_note_number_preferences')->insertOrIgnore([
            'company_id'              => $companyId,
            'is_auto_generate'        => true,
            'prefix'                  => self::DEFAULT_PREFIX,
            'next_number'             => 1,
            'restart_fiscal_year'     => false,
            'fiscal_year_start_month' => 4,
            'last_fiscal_year'        => null,
            'created_at'              => now(),
            'updated_at'              => now(),
        ]);

        return static::where('company_id', $companyId)->firstOrFail();
    }

    /**
     * Lock the preference row, handle fiscal year rollover, return the next credit note number, and increment.
     * Must be called inside an active DB::transaction().
     */
    public static function generateAndIncrement(?int $companyId, ?Carbon $creditNoteDate = null): string
    {
        static::getOrCreateForCompany($companyId);

        $query = $companyId === null
            ? static::whereNull('company_id')
            : static::where('company_id', $companyId);

        $pref = $query->lockForUpdate()->firstOrFail();
        $currentFy = $pref->currentFiscalYearLabel($creditNoteDate);

        if ($pref->restart_fiscal_year && $pref->last_fiscal_year !== null && $pref->last_fiscal_year !== $currentFy) {
            $pref->next_number = 1;
        }

        $number = $pref->formatNumber((int) $pref->next_number);

        $pref->next_number = (int) $pref->next_number + 1;
        $pref->last_fiscal_year = $currentFy;
        $pref->save();

        return $number;
    }
}
