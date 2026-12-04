<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountsDocumentFolder extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'accounts_document_folders';

    protected $fillable = [
        'company_id',
        'name',
        'permission_type',
        'created_by',
        'updated_by',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'accounts_document_folder_users', 'folder_id', 'user_id')
            ->withTimestamps();
    }

    public function documents(): HasMany
    {
        return $this->hasMany(AccountsDocument::class, 'folder_id');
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
     * Scope folders visible to the given user.
     * Workspace admins see all folders by default.
     */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if (!$user) {
            return $query->whereRaw('1 = 0');
        }

        if (self::userIsWorkspaceAdmin($user)) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($user) {
            $q->where('permission_type', 'all_users')
                ->orWhere('created_by', $user->id)
                ->orWhereHas('users', fn (Builder $uq) => $uq->where('users.id', $user->id));
        });
    }

    public static function userIsWorkspaceAdmin(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        if (strtolower((string) $user->type) === 'admin') {
            return true;
        }

        return strtolower((string) $user->role?->name) === 'admin';
    }
}
