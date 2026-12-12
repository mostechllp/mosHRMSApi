<?php

namespace App\Http\Controllers\Api\Admin\Accounts\ReportsHub;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Accounts\ReportsHub\UpdateReportSharesRequest;
use App\Models\AccountsCustomReport;
use App\Services\Accounts\ReportsHub\ReportAccessService;
use App\Services\Accounts\ReportsHub\ReportCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportShareApiController extends ApiController
{
    public function __construct(
        private readonly ReportCatalogService $catalogService,
        private readonly ReportAccessService $accessService
    ) {
    }

    public function sharedWithMe(Request $request): JsonResponse
    {
        $user = auth('api')->user();
        $filters = $request->only(['search', 'category', 'permission_level', 'shared_by', 'sort_by', 'sort_dir', 'per_page', 'page']);

        return $this->success(
            $this->catalogService->getSharedReports($user, $filters),
            'Shared reports fetched successfully'
        );
    }

    public function showShares(int $id): JsonResponse
    {
        $user = auth('api')->user();
        $report = AccountsCustomReport::with('shares')->find($id);

        if (!$report || !$this->accessService->canManageCustomReport($user, $report)) {
            return $this->error('Custom report not found or unauthorized.', 404);
        }

        return $this->success([
            'custom_report_id' => $report->id,
            'share_scope'      => $report->share_scope,
            'shared_with'      => $this->accessService->formatSharedWithSummary($report),
            'shares'           => $report->shares->map(fn ($s) => [
                'target_type'      => $s->target_type,
                'target_id'        => $s->target_id,
                'permission_level' => $s->permission_level,
            ])->values(),
        ]);
    }

    public function updateShares(UpdateReportSharesRequest $request, int $id): JsonResponse
    {
        $user = auth('api')->user();
        $report = AccountsCustomReport::find($id);

        if (!$report || !$this->accessService->canManageCustomReport($user, $report)) {
            return $this->error('Custom report not found or unauthorized.', 404);
        }

        $validated = $request->validated();

        DB::transaction(function () use ($report, $user, $validated) {
            $this->accessService->syncShares(
                $report,
                $user,
                $validated['share_scope'],
                $validated['permission_level'] ?? 'view_only',
                $validated['user_ids'] ?? [],
                $validated['role_ids'] ?? []
            );
        });

        $report->load('shares');

        return $this->success([
            'custom_report_id' => $report->id,
            'share_scope'      => $report->share_scope,
            'shared_with'      => $this->accessService->formatSharedWithSummary($report),
        ], 'Report sharing updated successfully');
    }
}
