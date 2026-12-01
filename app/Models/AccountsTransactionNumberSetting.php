<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AccountsTransactionNumberSetting extends Model
{
    use HasFactory;

    protected $table = 'accounts_transaction_number_settings';

    protected $fillable = [
        'company_id',
        'module',
        'auto_generate',
        'prefix',
        'next_number',
        'restart_fiscal_year',
        'updated_by',
    ];

    protected $casts = [
        'auto_generate' => 'boolean',
        'restart_fiscal_year' => 'boolean',
    ];

    /**
     * Get or initialize settings for a company and module.
     */
    public static function forModule(?int $companyId, string $module = 'invoice', string $defaultPrefix = 'INV-'): self
    {
        return static::firstOrCreate(
            ['company_id' => $companyId, 'module' => $module],
            [
                'auto_generate' => true,
                'prefix' => $defaultPrefix,
                'next_number' => '000001',
                'restart_fiscal_year' => false,
            ]
        );
    }

    /**
     * Format the current next number with its prefix.
     */
    public function formatNextNumber(): string
    {
        return ($this->prefix ?? '') . ($this->next_number ?? '000001');
    }

    /**
     * Increment the stored next_number while preserving zero-padding.
     */
    public function incrementNextNumber(): void
    {
        $current = (string) ($this->next_number ?? '000001');
        $padLength = strlen($current);
        $nextInt = ((int) $current) + 1;
        $this->next_number = str_pad((string) $nextInt, max($padLength, 1), '0', STR_PAD_LEFT);
        $this->save();
    }
};
