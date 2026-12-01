<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountsProjectUser extends Model
{
    use HasFactory;

    protected $table = 'accounts_project_users';

    protected $fillable = [
        'project_id',
        'user_id',
        'name',
        'email',
        'role',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(AccountsProject::class, 'project_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}

