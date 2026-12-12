<?php

namespace App\Http\Controllers\Api\Admin\Accounts\ReportsHub;

use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsCustomReport;
use App\Models\AccountsReportDefinition;
use App\Models\AccountsReportFavorite;
use App\Services\Accounts\ReportsHub\ReportAccessService;
use App\Services\Accounts\ReportsHub\ReportCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportFavoriteApiController extends ApiController
{
    public function __construct(
        private readonly ReportCatalogService $catalogService,
        private readonly ReportAccessService $accessService
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $user = auth('api')->user();
        $isEmployeePortal = str_contains($request->path(), 'employee/accounts/');
        $filters = $request->only(['search', 'category', 'sort_by', 'sort_dir', 'per_page', 'page']);

        return $this->success(
            $this->catalogService->getFavorites($user, $filters, $isEmployeePortal),
            'Favorite reports fetched successfully'
        );
    }

    public function toggle(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'report_type' => 'required|in:system,custom',
            'report_id'   => 'required_without:report_slug|integer',
            'report_slug' => 'required_if:report_type,system|string|max:120',
        ]);

        $user = auth('api')->user();
        $scopeId = $this->accessService->companyScopeId($user->company_id);
        $reportType = $validated['report_type'];

        if ($reportType === 'system') {
            $def = isset($validated['report_id'])
                ? AccountsReportDefinition::where('is_active', true)->find($validated['report_id'])
                : AccountsReportDefinition::where('is_active', true)->where('slug', $validated['report_slug'])->first();

            if (!$def) {
                return $this->error('Report definition not found.', 404);
            }
            $targetId = $def->id;
        } else {
            $custom = AccountsCustomReport::find($validated['report_id'] ?? 0);
            if (!$custom || !$this->accessService->canViewCustomReport($user, $custom)) {
                return $this->error('Custom report not found or access denied.', 404);
            }
            $targetId = $custom->id;
        }

        $targetKey = $this->catalogService->buildTargetKey($reportType, $targetId);

        $existing = AccountsReportFavorite::query()
            ->where('user_id', $user->id)
            ->where('company_scope_id', $scopeId)
            ->where('target_key', $targetKey)
            ->first();

        if ($existing) {
            $existing->delete();
            return $this->success([
                'report_type' => $reportType,
                'report_id'   => $targetId,
                'is_favorite' => false,
            ], 'Report removed from favorites');
        }

        AccountsReportFavorite::create([
            'company_id'           => $user->company_id,
            'company_scope_id'     => $scopeId,
            'user_id'              => $user->id,
            'report_type'          => $reportType,
            'report_definition_id' => $reportType === 'system' ? $targetId : null,
            'custom_report_id'     => $reportType === 'custom' ? $targetId : null,
            'target_key'           => $targetKey,
        ]);

        return $this->success([
            'report_type' => $reportType,
            'report_id'   => $targetId,
            'is_favorite' => true,
        ], 'Report added to favorites');
    }
}
