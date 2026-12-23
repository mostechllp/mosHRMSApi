<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsPaymentMade extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'accounts_payments_made';

    protected $fillable = [
        'company_id',
        'vendor_id',
        'vendor_name',
        'vendor_email',
        'payment_type',
        'payment_number',
        'payment_date',
        'reference_number',
        'currency',
        'amount_paid',
        'payment_mode',
        'paid_through',
        'tds_tax_name',
        'tds_rate',
        'tds_amount',
        'deposit_to',
        'applied_amount',
        'refunded_amount',
        'excess_amount',
        'internal_notes',
        'status',
        'source',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'payment_date' => 'date:Y-m-d',
        'amount_paid' => 'decimal:2',
        'tds_rate' => 'decimal:2',
        'tds_amount' => 'decimal:2',
        'applied_amount' => 'decimal:2',
        'refunded_amount' => 'decimal:2',
        'excess_amount' => 'decimal:2',
    ];

    protected $appends = ['amount_in_words'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(AccountsVendor::class, 'vendor_id');
    }

    public function bills(): HasMany
    {
        return $this->hasMany(AccountsPaymentMadeBill::class, 'payment_made_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(AccountsPaymentMadeAttachment::class, 'payment_made_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Format amount_paid into readable words (e.g. "Indian Rupee Three Thousand Three Hundred Thirty-Four Only").
     */
    public function getAmountInWordsAttribute(): string
    {
        return static::formatAmountInWords(
            (float) ($this->amount_paid ?? 0),
            $this->currency ?? RegionalSetting::getDefaultCurrency($this->company_id ?? null)
        );
    }

    /**
     * Convert a numeric amount and currency code to human-readable words.
     */
    public static function formatAmountInWords(float $amount, ?string $currency = null): string
    {
        $resolvedCurrency = strtoupper(trim((string) ($currency ?: RegionalSetting::getDefaultCurrency())));

        $currencyLabel = match ($resolvedCurrency) {
            'INR' => 'Indian Rupee',
            'USD' => 'US Dollar',
            'EUR' => 'Euro',
            'GBP' => 'British Pound',
            'AED' => 'UAE Dirham',
            'SAR' => 'Saudi Riyal',
            default => $resolvedCurrency ?: 'Indian Rupee',
        };

        $subUnitLabel = match ($resolvedCurrency) {
            'INR' => 'Paise',
            default => 'Cents',
        };

        $whole = (int) floor(abs($amount));
        $fraction = (int) round((abs($amount) - $whole) * 100);

        $words = $whole === 0 ? 'Zero' : static::numberToIndianWords($whole);

        if ($fraction > 0) {
            $fractionWords = static::numberToIndianWords($fraction);
            return "{$currencyLabel} {$words} and {$fractionWords} {$subUnitLabel} Only";
        }

        return "{$currencyLabel} {$words} Only";
    }

    private static function numberToIndianWords(int $number): string
    {
        $ones = [
            0 => '', 1 => 'One', 2 => 'Two', 3 => 'Three', 4 => 'Four',
            5 => 'Five', 6 => 'Six', 7 => 'Seven', 8 => 'Eight', 9 => 'Nine',
            10 => 'Ten', 11 => 'Eleven', 12 => 'Twelve', 13 => 'Thirteen', 14 => 'Fourteen',
            15 => 'Fifteen', 16 => 'Sixteen', 17 => 'Seventeen', 18 => 'Eighteen', 19 => 'Nineteen',
        ];
        $tens = [
            2 => 'Twenty', 3 => 'Thirty', 4 => 'Forty', 5 => 'Fifty',
            6 => 'Sixty', 7 => 'Seventy', 8 => 'Eighty', 9 => 'Ninety',
        ];

        $twoDigits = static function (int $n) use ($ones, $tens): string {
            if ($n < 20) {
                return $ones[$n];
            }
            $ten = intdiv($n, 10);
            $one = $n % 10;
            return $tens[$ten] . ($one > 0 ? '-' . $ones[$one] : '');
        };

        $parts = [];
        $crore = intdiv($number, 10000000);
        $number %= 10000000;
        $lakh = intdiv($number, 100000);
        $number %= 100000;
        $thousand = intdiv($number, 1000);
        $number %= 1000;
        $hundred = intdiv($number, 100);
        $remainder = $number % 100;

        if ($crore > 0) {
            $parts[] = static::numberToIndianWords($crore) . ' Crore';
        }
        if ($lakh > 0) {
            $parts[] = $twoDigits($lakh) . ' Lakh';
        }
        if ($thousand > 0) {
            $parts[] = $twoDigits($thousand) . ' Thousand';
        }
        if ($hundred > 0) {
            $parts[] = $ones[$hundred] . ' Hundred';
        }
        if ($remainder > 0) {
            $parts[] = $twoDigits($remainder);
        }

        return implode(' ', $parts);
    }
}
