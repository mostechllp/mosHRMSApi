<?php

namespace App\Http\Middleware;

use App\Models\AccountsReportDefinition;
use App\Services\Accounts\ReportsHub\ReportCatalogService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class TrackAccountsReportVisit
{
    public function __construct(private readonly ReportCatalogService $catalogService)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if (!$response->isSuccessful()) {
            return;
        }

        $user = auth('api')->user();
        if (!$user) {
            return;
        }

        $path = ltrim($request->path(), '/');
        if (str_ends_with($path, '/form-options') || str_contains($path, '/export')) {
            return;
        }

        $normalized = preg_replace('#^api/(?:admin/|employee/)?accounts/#', '', $path);
        if (!$normalized) {
            return;
        }

        // Normalize known aliases
        $normalized = str_replace('business-overview/', 'reports/', $normalized);
        if ($normalized === 'reports/detailed-ledger') {
            $normalized = 'reports/detailed-general-ledger';
        }

        $routeMap = Cache::remember('accounts_report_route_map_v1', 3600, function () {
            return AccountsReportDefinition::query()
                ->where('is_active', true)
                ->pluck('id', 'route_path')
                ->all();
        });

        $definitionId = $routeMap[$normalized] ?? null;
        if (!$definitionId) {
            return;
        }

        // Debounce rapid repeated refreshes per user+report (30s) to avoid write amplification
        $debounceKey = "acc_rep_visit:{$user->id}:{$definitionId}";
        if (!Cache::add($debounceKey, 1, 30)) {
            return;
        }

        try {
            $this->catalogService->recordVisit($user, 'system', (int) $definitionId);
        } catch (\Throwable) {
            // Never fail response termination due to visit tracking
        }
    }
}
