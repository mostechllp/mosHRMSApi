<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsCustomReport extends Model
{
    use SoftDeletes;

    protected $table = 'accounts_custom_reports';

    protected $fillable = [
        'company_id',
        'company_scope_id',
        'created_by',
        'creation_mode',
        'parent_report_id',
        'base_module',
        'name',
        'category',
        'description',
        'report_config',
        'share_scope',
        'is_archived',
    ];

    protected function casts(): array
    {
        return [
            'report_config' => 'array',
            'is_archived'   => 'boolean',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function parentReport(): BelongsTo
    {
        return $this->belongsTo(AccountsReportDefinition::class, 'parent_report_id');
    }

    public function shares(): HasMany
    {
        return $this->hasMany(AccountsCustomReportShare::class, 'custom_report_id');
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(AccountsReportSchedule::class, 'custom_report_id');
    }
}
