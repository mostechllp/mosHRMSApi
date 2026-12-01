<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsProject extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'accounts_projects';

    protected $fillable = [
        'company_id',
        'project_name',
        'project_code',
        'customer_id',
        'customer_name',
        'billing_method',
        'rate_per_hour',
        'description',
        'cost_budget',
        'revenue_budget',
        'budget_hours',
        'watchlist',
        'status',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'rate_per_hour'  => 'decimal:2',
        'cost_budget'    => 'decimal:2',
        'revenue_budget' => 'decimal:2',
        'budget_hours'   => 'decimal:2',
        'watchlist'      => 'boolean',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(AccountsCustomer::class, 'customer_id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(AccountsProjectTask::class, 'project_id');
    }

    public function users(): HasMany
    {
        return $this->hasMany(AccountsProjectUser::class, 'project_id');
    }

    public function timeLogs(): HasMany
    {
        return $this->hasMany(AccountsProjectTimeLog::class, 'project_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}

