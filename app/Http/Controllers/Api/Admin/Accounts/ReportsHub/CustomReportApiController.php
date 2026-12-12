<?php

namespace App\Http\Controllers\Api\Admin\Accounts\ReportsHub;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Accounts\ReportsHub\StoreCustomReportRequest;
use App\Http\Requests\Accounts\ReportsHub\UpdateCustomReportRequest;
use App\Models\AccountsCustomReport;
use App\Models\AccountsReportDefinition;
use App\Services\Accounts\ReportsHub\CustomReportExecutionService;
use App\Services\Accounts\ReportsHub\CustomReportMetadataRegistry;
use App\Services\Accounts\ReportsHub\ReportAccessService;
use App\Services\Accounts\ReportsHub\ReportCatalogService;
use App\Services\Accounts\ReportsHub\ScheduledReportGeneratorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomReportApiController extends ApiController
{
    public function __construct(
        private readonly ReportCatalogService $catalogService,
        private readonly ReportAccessService $accessService,
        private readonly CustomReportMetadataRegistry $metadataRegistry,
        private readonly CustomReportExecutionService $executionService,
        private readonly ScheduledReportGeneratorService $generatorService
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $user = auth('api')->user();
        $filters = $request->only(['schedule_type', 'parent_report', 'category', 'search', 'sort_by', 'sort_dir', 'per_page', 'page']);

        return $this->success(
            $this->catalogService->getMyReports($user, $filters),
            'My reports fetched successfully'
        );
    }

    public function createOptions(Request $request): JsonResponse
    {
        $isEmployeePortal = str_contains($request->path(), 'employee/accounts/');

        $existingReports = AccountsReportDefinition::query()
            ->where('is_active', true)
            ->where('supports_custom_clone', true)
            ->when($isEmployeePortal, fn ($q) => $q->where('employee_accessible', true))
            ->orderBy('sort_order')
            ->get(['id', 'slug', 'name', 'category', 'category_slug', 'default_filters', 'available_columns']);

        return $this->success([
            'existing_reports' => $existingReports,
            'builder_modules'  => $this->metadataRegistry->exportSchema(),
        ], 'Custom report options fetched successfully');
    }

    public function store(StoreCustomReportRequest $request): JsonResponse
    {
        $user = auth('api')->user();
        $validated = $request->validated();
        $scopeId = $this->accessService->companyScopeId($user->company_id);

        if ($validated['creation_mode'] === 'from_existing') {
            $parent = AccountsReportDefinition::where('is_active', true)->find($validated['parent_report_id']);
            if (!$parent || !$parent->supports_custom_clone) {
                return $this->error('Selected parent report cannot be customized.', 422);
            }
        } else {
            if (!$this->metadataRegistry->getModule((string) $validated['base_module'])) {
                return $this->error('Invalid base_module selected.', 422);
            }
        }

        $report = DB::transaction(function () use ($user, $scopeId, $validated) {
            $share = $validated['share'] ?? [];
            $shareScope = $share['share_scope'] ?? 'only_me';

            $report = AccountsCustomReport::create([
                'company_id'       => $user->company_id,
                'company_scope_id' => $scopeId,
                'created_by'       => $user->id,
                'creation_mode'    => $validated['creation_mode'],
                'parent_report_id' => $validated['creation_mode'] === 'from_existing' ? $validated['parent_report_id'] : null,
                'base_module'      => $validated['creation_mode'] === 'from_scratch' ? $validated['base_module'] : null,
                'name'             => $validated['name'],
                'category'         => $validated['category'],
                'description'      => $validated['description'] ?? null,
                'report_config'    => $validated['report_config'],
                'share_scope'      => $shareScope,
            ]);

            if ($shareScope !== 'only_me') {
                $this->accessService->syncShares(
                    $report,
                    $user,
                    $shareScope,
                    $share['permission_level'] ?? 'view_only',
                    $share['user_ids'] ?? [],
                    $share['role_ids'] ?? []
                );
            }

            return $report;
        });

        return $this->success($report->load(['parentReport:id,slug,name', 'shares']), 'Custom report created successfully', 201);
    }

    public function show(int $id): JsonResponse
    {
        $user = auth('api')->user();
        $report = AccountsCustomReport::with(['parentReport:id,slug,name', 'shares', 'creator:id,username,email'])->find($id);

        if (!$report || !$this->accessService->canViewCustomReport($user, $report)) {
            return $this->error('Custom report not found or access denied.', 404);
        }

        return $this->success($report);
    }

    public function update(UpdateCustomReportRequest $request, int $id): JsonResponse
    {
        $user = auth('api')->user();
        $report = AccountsCustomReport::find($id);

        if (!$report || !$this->accessService->canEditCustomReport($user, $report)) {
            return $this->error('Custom report not found or edit permission denied.', 403);
        }

        $report->update($request->validated());

        return $this->success($report->fresh(['parentReport:id,slug,name', 'shares']), 'Custom report updated successfully');
    }

    public function destroy(int $id): JsonResponse
    {
        $user = auth('api')->user();
        $report = AccountsCustomReport::find($id);

        if (!$report || !$this->accessService->canManageCustomReport($user, $report)) {
            return $this->error('Custom report not found or delete permission denied.', 403);
        }

        $report->delete();

        return $this->success(null, 'Custom report deleted successfully');
    }

    public function cloneReport(Request $request, int $id): JsonResponse
    {
        $user = auth('api')->user();
        $source = AccountsCustomReport::find($id);

        if (!$source || !$this->accessService->canViewCustomReport($user, $source)) {
            return $this->error('Custom report not found or access denied.', 404);
        }

        $clone = AccountsCustomReport::create([
            'company_id'       => $user->company_id,
            'company_scope_id' => $this->accessService->companyScopeId($user->company_id),
            'created_by'       => $user->id,
            'creation_mode'    => $source->creation_mode,
            'parent_report_id' => $source->parent_report_id,
            'base_module'      => $source->base_module,
            'name'             => $request->input('name', $source->name . ' (Copy)'),
            'category'         => $source->category,
            'description'      => $source->description,
            'report_config'    => $source->report_config,
            'share_scope'      => 'only_me',
        ]);

        return $this->success($clone, 'Custom report cloned successfully', 201);
    }

    public function run(Request $request, int $id): JsonResponse
    {
        $user = auth('api')->user();
        $report = AccountsCustomReport::with('parentReport')->find($id);

        if (!$report || !$this->accessService->canViewCustomReport($user, $report)) {
            return $this->error('Custom report not found or access denied.', 404);
        }

        $payload = $this->executionService->runCustomReport($report, $user->company_id, $request->all(), false);
        $this->catalogService->recordVisit($user, 'custom', $report->id);

        return $this->success($payload, 'Custom report executed successfully');
    }

    public function export(Request $request, int $id)
    {
        $user = auth('api')->user();
        $report = AccountsCustomReport::with('parentReport')->find($id);

        if (!$report || !$this->accessService->canExportCustomReport($user, $report)) {
            return $this->error('Custom report not found or export permission denied.', 403);
        }

        $format = strtolower((string) $request->input('format', 'pdf'));
        if (!in_array($format, ['pdf', 'xlsx', 'csv'], true)) {
            return $this->error('Invalid export format. Allowed: pdf, xlsx, csv.', 422);
        }

        $payload = $this->executionService->runCustomReport($report, $user->company_id, $request->all(), true);
        $rendered = $this->generatorService->renderPayloadToFormat($report->name, $payload, $format);

        return response($rendered['binary'], 200, [
            'Content-Type'        => $rendered['mime'],
            'Content-Disposition' => 'attachment; filename="' . $rendered['filename'] . '"',
        ]);
    }
}
