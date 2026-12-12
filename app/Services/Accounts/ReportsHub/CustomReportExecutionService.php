<?php

namespace App\Services\Accounts\ReportsHub;

use App\Models\AccountsCustomReport;
use App\Models\AccountsReportDefinition;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomReportExecutionService
{
    public function __construct(private readonly CustomReportQueryBuilderService $queryBuilder)
    {
    }

    public function runCustomReport(
        AccountsCustomReport $customReport,
        ?int $companyId,
        array $runtimeOverrides = [],
        bool $forExport = false
    ): array {
        $config = array_merge($customReport->report_config ?? [], $runtimeOverrides);

        if ($customReport->creation_mode === 'from_scratch') {
            $result = $this->queryBuilder->execute(
                (string) $customReport->base_module,
                $config,
                $companyId,
                (int) ($runtimeOverrides['page'] ?? 1),
                (int) ($runtimeOverrides['per_page'] ?? 100),
                $forExport
            );

            return array_merge($result, [
                'report' => [
                    'id'            => $customReport->id,
                    'name'          => $customReport->name,
                    'category'      => $customReport->category,
                    'creation_mode' => 'from_scratch',
                    'base_module'   => $customReport->base_module,
                ],
            ]);
        }

        // from_existing: delegate to parent system report controller action
        $definition = $customReport->parentReport ?? AccountsReportDefinition::findOrFail($customReport->parent_report_id);
        $payload = $this->executeSystemDefinition($definition, $companyId, $config);

        if (!empty($config['columns']) && is_array($config['columns']) && isset($payload['columns'], $payload['rows'])) {
            $payload = $this->projectColumns($payload, $config['columns']);
        }

        $payload['custom_report'] = [
            'id'            => $customReport->id,
            'name'          => $customReport->name,
            'category'      => $customReport->category,
            'creation_mode' => 'from_existing',
            'parent_slug'   => $definition->slug,
        ];

        return $payload;
    }

    public function executeSystemDefinition(
        AccountsReportDefinition $definition,
        ?int $companyId,
        array $filters = []
    ): array {
        $controller = app($definition->controller_class);
        $method = $definition->run_action;

        $syntheticRequest = Request::create('/' . ltrim($definition->route_path, '/'), 'POST', $filters);
        $response = $controller->{$method}($syntheticRequest);

        if ($response instanceof JsonResponse) {
            $decoded = $response->getData(true);
            return $decoded['data'] ?? $decoded;
        }

        return is_array($response) ? $response : [];
    }

    private function projectColumns(array $payload, array $selectedKeys): array
    {
        if (empty($payload['columns']) || !is_array($payload['columns'])) {
            return $payload;
        }

        $filteredCols = array_values(array_filter(
            $payload['columns'],
            fn ($col) => isset($col['key']) && in_array($col['key'], $selectedKeys, true)
        ));

        if (empty($filteredCols)) {
            return $payload;
        }

        $allowedKeys = array_column($filteredCols, 'key');
        $payload['columns'] = $filteredCols;

        if (!empty($payload['rows']) && is_array($payload['rows'])) {
            $payload['rows'] = array_map(function ($row) use ($allowedKeys) {
                if (!is_array($row)) {
                    return $row;
                }
                $filtered = [];
                foreach ($allowedKeys as $k) {
                    if (array_key_exists($k, $row)) {
                        $filtered[$k] = $row[$k];
                    }
                }
                return $filtered;
            }, $payload['rows']);
        }

        return $payload;
    }
}
