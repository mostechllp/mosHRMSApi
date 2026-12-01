<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsProjectTask extends Model
{
    use HasFactory;

    protected $table = 'accounts_project_tasks';

    protected $fillable = [
        'project_id',
        'name',
        'description',
        'billable',
        'rate_per_hour',
    ];

    protected $casts = [
        'billable'      => 'boolean',
        'rate_per_hour' => 'decimal:2',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(AccountsProject::class, 'project_id');
    }
}

