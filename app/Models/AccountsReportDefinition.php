<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountsReportDefinition extends Model
{
    protected $table = 'accounts_report_definitions';

    protected $fillable = [
        'slug',
        'name',
        'category',
        'category_slug',
        'description',
        'route_path',
        'form_options_path',
        'export_path',
        'controller_class',
        'run_action',
        'export_action',
        'service_class',
        'default_filters',
        'available_columns',
        'supports_scheduling',
        'supports_custom_clone',
        'employee_accessible',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'default_filters'       => 'array',
            'available_columns'     => 'array',
            'supports_scheduling'   => 'boolean',
            'supports_custom_clone' => 'boolean',
            'employee_accessible'   => 'boolean',
            'is_active'             => 'boolean',
        ];
    }

    public function customReports(): HasMany
    {
        return $this->hasMany(AccountsCustomReport::class, 'parent_report_id');
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(AccountsReportSchedule::class, 'report_definition_id');
    }
}
