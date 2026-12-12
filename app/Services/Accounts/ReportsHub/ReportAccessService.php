<?php

namespace App\Services\Accounts\ReportsHub;

use App\Models\AccountsCustomReport;
use App\Models\AccountsCustomReportShare;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class ReportAccessService
{
    public function companyScopeId(?int $companyId): int
    {
        return $companyId ?? 0;
    }

    public function canViewCustomReport(User $user, AccountsCustomReport $report): bool
    {
        if ($this->companyScopeId($user->company_id) !== (int) $report->company_scope_id) {
            return false;
        }

        if ((int) $report->created_by === (int) $user->id) {
            return true;
        }

        return $this->resolveSharePermission($user, $report) !== null;
    }

    public function canExportCustomReport(User $user, AccountsCustomReport $report): bool
    {
        if ($this->companyScopeId($user->company_id) !== (int) $report->company_scope_id) {
            return false;
        }

        if ((int) $report->created_by === (int) $user->id) {
            return true;
        }

        return in_array($this->resolveSharePermission($user, $report), ['view_and_export', 'view_export_and_edit'], true);
    }

    public function canEditCustomReport(User $user, AccountsCustomReport $report): bool
    {
        if ($this->companyScopeId($user->company_id) !== (int) $report->company_scope_id) {
            return false;
        }

        if ((int) $report->created_by === (int) $user->id) {
            return true;
        }

        return $this->resolveSharePermission($user, $report) === 'view_export_and_edit';
    }

    public function canManageCustomReport(User $user, AccountsCustomReport $report): bool
    {
        return $this->companyScopeId($user->company_id) === (int) $report->company_scope_id
            && (int) $report->created_by === (int) $user->id;
    }

    public function resolveSharePermission(User $user, AccountsCustomReport $report): ?string
    {
        if ($report->share_scope === 'only_me') {
            return null;
        }

        $shares = $report->relationLoaded('shares')
            ? $report->shares
            : $report->shares()->get();

        $matchedLevels = [];
        foreach ($shares as $share) {
            if ($share->target_type === 'everyone' && $report->share_scope === 'everyone') {
                $matchedLevels[] = $share->permission_level;
            } elseif ($share->target_type === 'user' && (int) $share->target_id === (int) $user->id) {
                $matchedLevels[] = $share->permission_level;
            } elseif ($share->target_type === 'role' && $user->role_id && (int) $share->target_id === (int) $user->role_id) {
                $matchedLevels[] = $share->permission_level;
            }
        }

        if (empty($matchedLevels)) {
            return null;
        }

        $rank = [
            'view_only'            => 1,
            'view_and_export'      => 2,
            'view_export_and_edit' => 3,
        ];

        usort($matchedLevels, fn (string $a, string $b) => ($rank[$b] ?? 0) <=> ($rank[$a] ?? 0));

        return $matchedLevels[0];
    }

    /**
     * Scope a query to custom reports shared with the given user (excluding their own).
     */
    public function scopeSharedWithUser(Builder $query, User $user): Builder
    {
        $scopeId = $this->companyScopeId($user->company_id);

        return $query
            ->where('company_scope_id', $scopeId)
            ->where('created_by', '!=', $user->id)
            ->where('share_scope', '!=', 'only_me')
            ->where(function (Builder $q) use ($user) {
                $q->where('share_scope', 'everyone')
                    ->orWhereHas('shares', function (Builder $sq) use ($user) {
                        $sq->where(function (Builder $target) use ($user) {
                            $target->where(fn (Builder $u) => $u->where('target_type', 'user')->where('target_id', $user->id));
                            if ($user->role_id) {
                                $target->orWhere(fn (Builder $r) => $r->where('target_type', 'role')->where('target_id', $user->role_id));
                            }
                        });
                    });
            });
    }

    public function formatSharedWithSummary(AccountsCustomReport $report): array
    {
        if ($report->share_scope === 'only_me') {
            return ['scope' => 'only_me', 'label' => 'Only Me'];
        }
        if ($report->share_scope === 'everyone') {
            return ['scope' => 'everyone', 'label' => 'Everyone'];
        }

        $shares = $report->relationLoaded('shares') ? $report->shares : $report->shares()->get();
        $count = $shares->count();

        if ($report->share_scope === 'specific_roles') {
            return [
                'scope' => 'specific_roles',
                'label' => $count === 1 ? '1 Role' : "{$count} Roles",
            ];
        }

        return [
            'scope' => 'specific_users',
            'label' => $count === 1 ? '1 User' : "{$count} Users",
        ];
    }

    public function syncShares(
        AccountsCustomReport $report,
        User $actor,
        string $shareScope,
        string $permissionLevel,
        array $userIds = [],
        array $roleIds = []
    ): void {
        $scopeId = $this->companyScopeId($report->company_id);
        $report->update(['share_scope' => $shareScope]);
        $report->shares()->delete();

        if ($shareScope === 'only_me') {
            return;
        }

        if ($shareScope === 'everyone') {
            AccountsCustomReportShare::create([
                'company_id'       => $report->company_id,
                'company_scope_id' => $scopeId,
                'custom_report_id' => $report->id,
                'shared_by'        => $actor->id,
                'target_type'      => 'everyone',
                'target_id'        => 0,
                'permission_level' => $permissionLevel,
            ]);
            return;
        }

        if ($shareScope === 'specific_users') {
            $validUserIds = User::query()
                ->when($report->company_id !== null, fn ($q) => $q->where('company_id', $report->company_id), fn ($q) => $q->whereNull('company_id'))
                ->whereIn('id', array_unique(array_map('intval', $userIds)))
                ->where('id', '!=', $report->created_by)
                ->pluck('id');

            foreach ($validUserIds as $uid) {
                AccountsCustomReportShare::create([
                    'company_id'       => $report->company_id,
                    'company_scope_id' => $scopeId,
                    'custom_report_id' => $report->id,
                    'shared_by'        => $actor->id,
                    'target_type'      => 'user',
                    'target_id'        => $uid,
                    'permission_level' => $permissionLevel,
                ]);
            }
            return;
        }

        if ($shareScope === 'specific_roles') {
            foreach (array_unique(array_map('intval', $roleIds)) as $rid) {
                if ($rid <= 0) {
                    continue;
                }
                AccountsCustomReportShare::create([
                    'company_id'       => $report->company_id,
                    'company_scope_id' => $scopeId,
                    'custom_report_id' => $report->id,
                    'shared_by'        => $actor->id,
                    'target_type'      => 'role',
                    'target_id'        => $rid,
                    'permission_level' => $permissionLevel,
                ]);
            }
        }
    }
}
