<?php

namespace App\Services\Accounts\ReportsHub;

use App\Models\AccountsCustomReport;
use App\Models\AccountsReportDefinition;
use App\Models\AccountsReportFavorite;
use App\Models\AccountsReportSchedule;
use App\Models\AccountsReportVisit;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReportCatalogService
{
    public function __construct(private readonly ReportAccessService $accessService)
    {
    }

    public function buildTargetKey(string $reportType, int $id): string
    {
        return "{$reportType}:{$id}";
    }

    public function recordVisit(User $user, string $reportType, int $reportId): void
    {
        $scopeId = $this->accessService->companyScopeId($user->company_id);
        $targetKey = $this->buildTargetKey($reportType, $reportId);
        $now = now();

        DB::transaction(function () use ($user, $scopeId, $reportType, $reportId, $targetKey, $now) {
            $visit = AccountsReportVisit::query()
                ->where('user_id', $user->id)
                ->where('company_scope_id', $scopeId)
                ->where('target_key', $targetKey)
                ->lockForUpdate()
                ->first();

            if ($visit) {
                $visit->update([
                    'last_visited_at' => $now,
                    'visit_count'     => $visit->visit_count + 1,
                ]);
                return;
            }

            AccountsReportVisit::create([
                'company_id'           => $user->company_id,
                'company_scope_id'     => $scopeId,
                'user_id'              => $user->id,
                'report_type'          => $reportType,
                'report_definition_id' => $reportType === 'system' ? $reportId : null,
                'custom_report_id'     => $reportType === 'custom' ? $reportId : null,
                'target_key'           => $targetKey,
                'last_visited_at'      => $now,
                'visit_count'          => 1,
            ]);
        });
    }

    public function getHomeData(User $user, array $filters = [], bool $employeePortalOnly = false): array
    {
        $scopeId = $this->accessService->companyScopeId($user->company_id);
        $favoritesMap = $this->getUserFavoritesMap($user, $scopeId);
        $visitsMap = $this->getUserVisitsMap($user, $scopeId);
        $schedulesMap = $this->getActiveSchedulesCountMap($scopeId);

        $systemReports = AccountsReportDefinition::query()
            ->where('is_active', true)
            ->when($employeePortalOnly, fn ($q) => $q->where('employee_accessible', true))
            ->orderBy('sort_order')
            ->get();

        $myCustomReports = AccountsCustomReport::query()
            ->with(['creator:id,username,email', 'parentReport:id,slug,name', 'shares'])
            ->where('company_scope_id', $scopeId)
            ->where('created_by', $user->id)
            ->where('is_archived', false)
            ->get();

        $sharedCustomReports = $this->accessService
            ->scopeSharedWithUser(
                AccountsCustomReport::query()->with(['creator:id,username,email', 'parentReport:id,slug,name', 'shares']),
                $user
            )
            ->where('is_archived', false)
            ->get();

        $allItems = collect();

        foreach ($systemReports as $def) {
            $allItems->push($this->formatSystemReportItem($def, $favoritesMap, $visitsMap, $schedulesMap));
        }
        foreach ($myCustomReports as $rep) {
            $allItems->push($this->formatCustomReportItem($rep, $user, $favoritesMap, $visitsMap, $schedulesMap));
        }
        foreach ($sharedCustomReports as $rep) {
            $allItems->push($this->formatCustomReportItem($rep, $user, $favoritesMap, $visitsMap, $schedulesMap));
        }

        $counts = [
            'all'               => $allItems->count(),
            'favorites'         => $allItems->where('is_favorite', true)->count(),
            'my_reports'        => $myCustomReports->count(),
            'shared_reports'    => $sharedCustomReports->count(),
            'scheduled_reports' => AccountsReportSchedule::query()
                ->where('company_scope_id', $scopeId)
                ->where('status', 'active')
                ->count(),
        ];

        $filtered = $this->applyItemFilters($allItems, $filters);
        $perPage = max(1, min(200, (int) ($filters['per_page'] ?? 100)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $total = $filtered->count();
        $paged = $filtered->forPage($page, $perPage)->values();

        return [
            'total_count' => $counts['all'],
            'counts'      => $counts,
            'items'       => $paged,
            'meta'        => [
                'current_page' => $page,
                'per_page'     => $perPage,
                'total'        => $total,
                'last_page'    => max(1, (int) ceil($total / $perPage)),
            ],
        ];
    }

    public function getFavorites(User $user, array $filters = [], bool $employeePortalOnly = false): array
    {
        $filters['favorites_only'] = true;
        return $this->getHomeData($user, $filters, $employeePortalOnly);
    }

    public function getSharedReports(User $user, array $filters = []): array
    {
        $scopeId = $this->accessService->companyScopeId($user->company_id);
        $favoritesMap = $this->getUserFavoritesMap($user, $scopeId);
        $visitsMap = $this->getUserVisitsMap($user, $scopeId);
        $schedulesMap = $this->getActiveSchedulesCountMap($scopeId);

        $shared = $this->accessService
            ->scopeSharedWithUser(
                AccountsCustomReport::query()->with(['creator:id,username,email', 'parentReport:id,slug,name', 'shares']),
                $user
            )
            ->where('is_archived', false)
            ->get()
            ->map(fn (AccountsCustomReport $rep) => $this->formatCustomReportItem($rep, $user, $favoritesMap, $visitsMap, $schedulesMap));

        if (!empty($filters['permission_level'])) {
            $shared = $shared->filter(fn (array $item) => ($item['permission_level'] ?? null) === $filters['permission_level']);
        }
        if (!empty($filters['shared_by'])) {
            $sharedBy = (int) $filters['shared_by'];
            $shared = $shared->filter(fn (array $item) => (int) ($item['created_by']['user_id'] ?? 0) === $sharedBy);
        }

        $filtered = $this->applyItemFilters($shared, $filters);
        $perPage = max(1, min(200, (int) ($filters['per_page'] ?? 50)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $total = $filtered->count();

        return [
            'items' => $filtered->forPage($page, $perPage)->values(),
            'meta'  => [
                'current_page' => $page,
                'per_page'     => $perPage,
                'total'        => $total,
                'last_page'    => max(1, (int) ceil($total / $perPage)),
            ],
        ];
    }

    public function getMyReports(User $user, array $filters = []): array
    {
        $scopeId = $this->accessService->companyScopeId($user->company_id);
        $favoritesMap = $this->getUserFavoritesMap($user, $scopeId);
        $visitsMap = $this->getUserVisitsMap($user, $scopeId);
        $schedulesMap = $this->getActiveSchedulesCountMap($scopeId);

        $reports = AccountsCustomReport::query()
            ->with(['creator:id,username,email', 'parentReport:id,slug,name', 'shares'])
            ->where('company_scope_id', $scopeId)
            ->where('created_by', $user->id)
            ->where('is_archived', false)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (AccountsCustomReport $rep) => $this->formatCustomReportItem($rep, $user, $favoritesMap, $visitsMap, $schedulesMap));

        if (!empty($filters['schedule_type']) && $filters['schedule_type'] !== 'all') {
            $wantScheduled = $filters['schedule_type'] === 'scheduled';
            $reports = $reports->filter(fn (array $item) => $item['is_scheduled'] === $wantScheduled);
        }

        if (!empty($filters['parent_report']) && $filters['parent_report'] !== 'all') {
            $parent = (string) $filters['parent_report'];
            if ($parent === 'from_scratch') {
                $reports = $reports->filter(fn (array $item) => ($item['creation_mode'] ?? null) === 'from_scratch');
            } else {
                $reports = $reports->filter(fn (array $item) => ($item['parent_report']['slug'] ?? null) === $parent);
            }
        }

        $filtered = $this->applyItemFilters($reports, $filters);
        $perPage = max(1, min(200, (int) ($filters['per_page'] ?? 50)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $total = $filtered->count();

        return [
            'items' => $filtered->forPage($page, $perPage)->values(),
            'meta'  => [
                'current_page' => $page,
                'per_page'     => $perPage,
                'total'        => $total,
                'last_page'    => max(1, (int) ceil($total / $perPage)),
            ],
        ];
    }

    public function getCategories(User $user, bool $employeePortalOnly = false): array
    {
        $defs = AccountsReportDefinition::query()
            ->where('is_active', true)
            ->when($employeePortalOnly, fn ($q) => $q->where('employee_accessible', true))
            ->orderBy('sort_order')
            ->get();

        return $defs
            ->groupBy('category_slug')
            ->map(function (Collection $group, string $slug) {
                $first = $group->first();
                return [
                    'slug'  => $slug,
                    'name'  => $first->category,
                    'count' => $group->count(),
                ];
            })
            ->values()
            ->all();
    }

    private function formatSystemReportItem(
        AccountsReportDefinition $def,
        array $favoritesMap,
        array $visitsMap,
        array $schedulesMap
    ): array {
        $key = $this->buildTargetKey('system', $def->id);
        $schedCount = $schedulesMap[$key] ?? 0;

        return [
            'uid'                    => $key,
            'report_type'            => 'system',
            'id'                     => $def->id,
            'slug'                   => $def->slug,
            'name'                   => $def->name,
            'category'               => $def->category,
            'category_slug'          => $def->category_slug,
            'route_path'             => $def->route_path,
            'form_options_path'      => $def->form_options_path,
            'export_path'            => $def->export_path,
            'is_favorite'            => isset($favoritesMap[$key]),
            'is_scheduled'           => $schedCount > 0,
            'active_schedules_count' => $schedCount,
            'created_by'             => [
                'type'       => 'system',
                'label'      => 'System Generated',
                'user_id'    => null,
                'name'       => null,
                'created_at' => null,
            ],
            'last_visited_at'        => $visitsMap[$key] ?? null,
            'shared_with'            => null,
            'permissions'            => [
                'can_view'     => true,
                'can_export'   => true,
                'can_edit'     => false,
                'can_delete'   => false,
                'can_share'    => false,
                'can_schedule' => (bool) $def->supports_scheduling,
            ],
        ];
    }

    private function formatCustomReportItem(
        AccountsCustomReport $rep,
        User $viewer,
        array $favoritesMap,
        array $visitsMap,
        array $schedulesMap
    ): array {
        $key = $this->buildTargetKey('custom', $rep->id);
        $schedCount = $schedulesMap[$key] ?? 0;
        $isOwner = (int) $rep->created_by === (int) $viewer->id;
        $shareLevel = $isOwner ? 'owner' : $this->accessService->resolveSharePermission($viewer, $rep);

        return [
            'uid'                    => $key,
            'report_type'            => 'custom',
            'id'                     => $rep->id,
            'slug'                   => null,
            'name'                   => $rep->name,
            'category'               => $rep->category,
            'category_slug'          => Str::slug($rep->category),
            'creation_mode'          => $rep->creation_mode,
            'base_module'            => $rep->base_module,
            'parent_report'          => $rep->parentReport ? [
                'id'   => $rep->parentReport->id,
                'slug' => $rep->parentReport->slug,
                'name' => $rep->parentReport->name,
            ] : null,
            'route_path'             => "reports/hub/custom/{$rep->id}/run",
            'export_path'            => "reports/hub/custom/{$rep->id}/export",
            'is_favorite'            => isset($favoritesMap[$key]),
            'is_scheduled'           => $schedCount > 0,
            'active_schedules_count' => $schedCount,
            'created_by'             => [
                'type'       => 'user',
                'label'      => $rep->creator?->username ?? $rep->creator?->email ?? 'User',
                'user_id'    => $rep->created_by,
                'name'       => $rep->creator?->username ?? $rep->creator?->email ?? 'User',
                'created_at' => $rep->created_at?->toIso8601String(),
            ],
            'last_visited_at'        => $visitsMap[$key] ?? null,
            'shared_with'            => $this->accessService->formatSharedWithSummary($rep),
            'permission_level'       => $shareLevel,
            'permissions'            => [
                'can_view'     => true,
                'can_export'   => $isOwner || in_array($shareLevel, ['view_and_export', 'view_export_and_edit'], true),
                'can_edit'     => $isOwner || $shareLevel === 'view_export_and_edit',
                'can_delete'   => $isOwner,
                'can_share'    => $isOwner,
                'can_schedule' => $isOwner || in_array($shareLevel, ['view_and_export', 'view_export_and_edit'], true),
            ],
        ];
    }

    private function applyItemFilters(Collection $items, array $filters): Collection
    {
        if (!empty($filters['search'])) {
            $needle = strtolower(trim((string) $filters['search']));
            $items = $items->filter(fn (array $item) => str_contains(strtolower($item['name']), $needle)
                || str_contains(strtolower($item['category']), $needle));
        }

        if (!empty($filters['category']) && $filters['category'] !== 'all') {
            $cat = strtolower((string) $filters['category']);
            $items = $items->filter(fn (array $item) => strtolower($item['category_slug']) === $cat
                || strtolower($item['category']) === $cat);
        }

        if (!empty($filters['source']) && $filters['source'] !== 'all') {
            $src = (string) $filters['source'];
            $items = $items->filter(function (array $item) use ($src) {
                return match ($src) {
                    'system' => $item['report_type'] === 'system',
                    'custom' => $item['report_type'] === 'custom' && ($item['permission_level'] ?? null) === 'owner',
                    'shared' => $item['report_type'] === 'custom' && ($item['permission_level'] ?? null) !== 'owner',
                    default  => true,
                };
            });
        }

        if (!empty($filters['favorites_only'])) {
            $items = $items->where('is_favorite', true);
        }

        $sortBy = $filters['sort_by'] ?? 'default';
        $sortDir = strtolower((string) ($filters['sort_dir'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';

        if ($sortBy !== 'default') {
            $items = $items->sortBy(function (array $item) use ($sortBy) {
                return match ($sortBy) {
                    'name'            => strtolower($item['name']),
                    'category'        => strtolower($item['category']),
                    'last_visited_at' => $item['last_visited_at'] ?? '',
                    'created_at'      => $item['created_by']['created_at'] ?? '',
                    default           => strtolower($item['name']),
                };
            }, SORT_REGULAR, $sortDir === 'desc');
        }

        return $items->values();
    }

    private function getUserFavoritesMap(User $user, int $scopeId): array
    {
        return AccountsReportFavorite::query()
            ->where('user_id', $user->id)
            ->where('company_scope_id', $scopeId)
            ->pluck('target_key')
            ->flip()
            ->all();
    }

    private function getUserVisitsMap(User $user, int $scopeId): array
    {
        return AccountsReportVisit::query()
            ->where('user_id', $user->id)
            ->where('company_scope_id', $scopeId)
            ->get(['target_key', 'last_visited_at'])
            ->mapWithKeys(fn (AccountsReportVisit $v) => [$v->target_key => $v->last_visited_at?->toIso8601String()])
            ->all();
    }

    private function getActiveSchedulesCountMap(int $scopeId): array
    {
        $rows = AccountsReportSchedule::query()
            ->where('company_scope_id', $scopeId)
            ->where('status', 'active')
            ->get(['report_type', 'report_definition_id', 'custom_report_id']);

        $map = [];
        foreach ($rows as $row) {
            $id = $row->report_type === 'system' ? $row->report_definition_id : $row->custom_report_id;
            if (!$id) {
                continue;
            }
            $key = $this->buildTargetKey($row->report_type, (int) $id);
            $map[$key] = ($map[$key] ?? 0) + 1;
        }

        return $map;
    }
}
