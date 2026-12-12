<?php

namespace App\Http\Controllers\Api\Admin\Accounts\ReportsHub;

use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsCustomReport;
use App\Models\AccountsReportDefinition;
use App\Services\Accounts\ReportsHub\ReportAccessService;
use App\Services\Accounts\ReportsHub\ReportCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportHubApiController extends ApiController
{
    public function __construct(
        private readonly ReportCatalogService $catalogService,
        private readonly ReportAccessService $accessService
    ) {
    }

    public function home(Request $request): JsonResponse
    {
        $user = auth('api')->user();
        $isEmployeePortal = str_contains($request->path(), 'employee/accounts/');

        $filters = $request->only([
            'search', 'category', 'source', 'favorites_only', 'sort_by', 'sort_dir', 'per_page', 'page',
        ]);

        return $this->success(
            $this->catalogService->getHomeData($user, $filters, $isEmployeePortal),
            'Reports fetched successfully'
        );
    }

    public function categories(Request $request): JsonResponse
    {
        $user = auth('api')->user();
        $isEmployeePortal = str_contains($request->path(), 'employee/accounts/');

        return $this->success(
            $this->catalogService->getCategories($user, $isEmployeePortal),
            'Report categories fetched successfully'
        );
    }

    public function recordVisit(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'report_type' => 'required|in:system,custom',
            'report_id'   => 'required_without:report_slug|integer',
            'report_slug' => 'required_if:report_type,system|string|max:120',
        ]);

        $user = auth('api')->user();
        $reportType = $validated['report_type'];

        if ($reportType === 'system') {
            $def = isset($validated['report_id'])
                ? AccountsReportDefinition::where('is_active', true)->find($validated['report_id'])
                : AccountsReportDefinition::where('is_active', true)->where('slug', $validated['report_slug'])->first();

            if (!$def) {
                return $this->error('Report definition not found.', 404);
            }

            $this->catalogService->recordVisit($user, 'system', $def->id);

            return $this->success(['report_type' => 'system', 'report_id' => $def->id], 'Visit recorded');
        }

        $custom = AccountsCustomReport::find($validated['report_id'] ?? 0);
        if (!$custom || !$this->accessService->canViewCustomReport($user, $custom)) {
            return $this->error('Custom report not found or access denied.', 404);
        }

        $this->catalogService->recordVisit($user, 'custom', $custom->id);

        return $this->success(['report_type' => 'custom', 'report_id' => $custom->id], 'Visit recorded');
    }
}
