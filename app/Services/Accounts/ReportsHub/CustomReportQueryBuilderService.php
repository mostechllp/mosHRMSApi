<?php

namespace App\Services\Accounts\ReportsHub;

use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomReportQueryBuilderService
{
    public function __construct(private readonly CustomReportMetadataRegistry $registry)
    {
    }

    public function execute(
        string $moduleKey,
        array $config,
        ?int $companyId,
        int $page = 1,
        int $perPage = 100,
        bool $forExport = false
    ): array {
        $module = $this->registry->getModule($moduleKey);
        if (!$module) {
            throw ValidationException::withMessages([
                'base_module' => ["Unsupported module '{$moduleKey}'."],
            ]);
        }

        $baseTable = $module['table'];
        $fields = $module['fields'];
        $relations = $module['relations'] ?? [];

        $selectedCols = $config['columns'] ?? array_slice(array_keys($fields), 0, 6);
        $groupByCols = $config['group_by'] ?? [];
        $aggregations = $config['aggregations'] ?? [];
        $filters = $config['filters'] ?? [];
        $sortRules = $config['sort'] ?? [];
        $filterLogic = strtoupper((string) ($config['filter_logic'] ?? 'AND')) === 'OR' ? 'OR' : 'AND';

        $neededRelations = $this->resolveNeededRelations(
            $fields,
            array_merge($selectedCols, $groupByCols, array_column($filters, 'field'), array_column($aggregations, 'field'), array_column($sortRules, 'field'))
        );

        $query = DB::table($baseTable);

        // Strict tenant isolation
        if ($companyId !== null) {
            $query->where("{$baseTable}.company_id", $companyId);
        } else {
            $query->whereNull("{$baseTable}.company_id");
        }

        foreach ($neededRelations as $relName) {
            $rel = $relations[$relName];
            $query->leftJoin(
                "{$rel['table']} as {$rel['alias']}",
                "{$baseTable}.{$rel['local_key']}",
                '=',
                "{$rel['alias']}.{$rel['foreign_key']}"
            );
        }

        $this->applyDateWindow($query, $module, $config);
        $this->applyFilters($query, $fields, $filters, $filterLogic);

        $isGrouped = !empty($groupByCols) || !empty($aggregations);
        $outputColumns = [];

        if ($isGrouped) {
            $selects = [];
            foreach ($groupByCols as $colKey) {
                $meta = $this->requireField($fields, $colKey, 'group_by');
                $alias = $this->safeAlias($colKey);
                $selects[] = "{$meta['column']} as {$alias}";
                $query->groupBy($meta['column']);
                $outputColumns[] = ['key' => $alias, 'label' => $meta['label'], 'type' => $meta['type']];
            }

            foreach ($aggregations as $agg) {
                $colKey = (string) ($agg['field'] ?? '');
                $fn = strtolower((string) ($agg['fn'] ?? 'sum'));
                if (!in_array($fn, ['sum', 'avg', 'min', 'max', 'count'], true)) {
                    throw ValidationException::withMessages(['aggregations' => ["Invalid aggregation function '{$fn}'."]]);
                }
                $meta = $this->requireField($fields, $colKey, 'aggregations');
                $alias = $this->safeAlias((string) ($agg['alias'] ?? "{$fn}_{$colKey}"));
                $sqlFn = strtoupper($fn);
                $selects[] = DB::raw("{$sqlFn}({$meta['column']}) as {$alias}");
                $outputColumns[] = ['key' => $alias, 'label' => strtoupper($fn) . ' ' . $meta['label'], 'type' => $fn === 'count' ? 'number' : $meta['type']];
            }

            if (empty($selects)) {
                $selects[] = DB::raw('COUNT(*) as record_count');
                $outputColumns[] = ['key' => 'record_count', 'label' => 'Count', 'type' => 'number'];
            }
            $query->select($selects);
        } else {
            $selects = [];
            foreach ($selectedCols as $colKey) {
                $meta = $this->requireField($fields, $colKey, 'columns');
                $alias = $this->safeAlias($colKey);
                $selects[] = "{$meta['column']} as {$alias}";
                $outputColumns[] = ['key' => $alias, 'label' => $meta['label'], 'type' => $meta['type']];
            }
            $query->select($selects);
        }

        foreach ($sortRules as $rule) {
            $fieldKey = (string) ($rule['field'] ?? '');
            $dir = strtolower((string) ($rule['direction'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
            if (isset($fields[$fieldKey])) {
                $query->orderBy($fields[$fieldKey]['column'], $dir);
            }
        }

        if ($forExport) {
            $rows = $query->limit(10000)->get()->map(fn ($r) => (array) $r)->all();
            return [
                'columns' => $outputColumns,
                'rows'    => $rows,
                'summary' => ['total_rows' => count($rows)],
                'meta'    => ['total' => count($rows), 'capped_at' => 10000],
            ];
        }

        $perPage = max(1, min(200, $perPage));
        $paginator = $query->paginate($perPage, ['*'], 'page', max(1, $page));

        return [
            'columns' => $outputColumns,
            'rows'    => collect($paginator->items())->map(fn ($r) => (array) $r)->all(),
            'summary' => ['total_rows' => $paginator->total()],
            'meta'    => [
                'current_page' => $paginator->currentPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
                'last_page'    => $paginator->lastPage(),
            ],
        ];
    }

    private function applyDateWindow(Builder $query, array $module, array $config): void
    {
        $dateRange = $config['date_range'] ?? null;
        if (!$dateRange || $dateRange === 'all') {
            return;
        }

        $dateFieldKey = (string) ($config['date_field'] ?? $module['default_date_field']);
        $column = $module['fields'][$dateFieldKey]['column'] ?? "{$module['table']}.{$module['default_date_field']}";

        [$from, $to] = $this->resolveDateRange(
            (string) $dateRange,
            $config['from_date'] ?? null,
            $config['to_date'] ?? null
        );

        if ($from) {
            $query->whereDate($column, '>=', $from);
        }
        if ($to) {
            $query->whereDate($column, '<=', $to);
        }
    }

    private function applyFilters(Builder $query, array $fields, array $filters, string $logic): void
    {
        if (empty($filters)) {
            return;
        }

        $query->where(function (Builder $group) use ($fields, $filters, $logic) {
            foreach ($filters as $filter) {
                $fieldKey = (string) ($filter['field'] ?? '');
                $operator = strtolower((string) ($filter['operator'] ?? '='));
                $value = $filter['value'] ?? null;

                $meta = $this->requireField($fields, $fieldKey, 'filters');
                $allowedOps = CustomReportMetadataRegistry::OPERATORS_BY_TYPE[$meta['type']] ?? ['='];
                if (!in_array($operator, $allowedOps, true)) {
                    throw ValidationException::withMessages([
                        'filters' => ["Operator '{$operator}' is not allowed for '{$fieldKey}'."],
                    ]);
                }

                $method = $logic === 'OR' ? 'orWhere' : 'where';
                $col = $meta['column'];

                $group->{$method}(function (Builder $q) use ($col, $operator, $value) {
                    match ($operator) {
                        '=', '!='      => $q->where($col, $operator, $value),
                        '>', '>=', '<', '<=' => $q->where($col, $operator, $value),
                        'contains'     => $q->where($col, 'like', '%' . $value . '%'),
                        'starts_with'  => $q->where($col, 'like', $value . '%'),
                        'ends_with'    => $q->where($col, 'like', '%' . $value),
                        'is_empty'     => $q->whereNull($col)->orWhere($col, '=', ''),
                        'is_not_empty' => $q->whereNotNull($col)->where($col, '!=', ''),
                        'in'           => $q->whereIn($col, is_array($value) ? $value : [$value]),
                        'not_in'       => $q->whereNotIn($col, is_array($value) ? $value : [$value]),
                        'before'       => $q->whereDate($col, '<', $value),
                        'after'        => $q->whereDate($col, '>', $value),
                        'between'      => is_array($value) && count($value) === 2
                            ? $q->whereBetween($col, [$value[0], $value[1]])
                            : null,
                        'preset'       => $this->applyPresetToColumn($q, $col, (string) $value),
                        default        => null,
                    };
                });
            }
        });
    }

    private function applyPresetToColumn(Builder $q, string $col, string $preset): void
    {
        [$from, $to] = $this->resolveDateRange($preset, null, null);
        if ($from) {
            $q->whereDate($col, '>=', $from);
        }
        if ($to) {
            $q->whereDate($col, '<=', $to);
        }
    }

    private function resolveDateRange(string $range, ?string $fromDate, ?string $toDate): array
    {
        $now = Carbon::now();

        return match ($range) {
            'today'          => [$now->toDateString(), $now->toDateString()],
            'yesterday'      => [$now->copy()->subDay()->toDateString(), $now->copy()->subDay()->toDateString()],
            'this_week'      => [$now->copy()->startOfWeek()->toDateString(), $now->copy()->endOfWeek()->toDateString()],
            'last_week', 'previous_week' => [$now->copy()->subWeek()->startOfWeek()->toDateString(), $now->copy()->subWeek()->endOfWeek()->toDateString()],
            'this_month'     => [$now->copy()->startOfMonth()->toDateString(), $now->copy()->endOfMonth()->toDateString()],
            'last_month', 'previous_month' => [$now->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(), $now->copy()->subMonthNoOverflow()->endOfMonth()->toDateString()],
            'this_quarter'   => [$now->copy()->startOfQuarter()->toDateString(), $now->copy()->endOfQuarter()->toDateString()],
            'this_year'      => [$now->copy()->startOfYear()->toDateString(), $now->copy()->endOfYear()->toDateString()],
            'last_year', 'previous_year' => [$now->copy()->subYear()->startOfYear()->toDateString(), $now->copy()->subYear()->endOfYear()->toDateString()],
            'custom'         => [$fromDate, $toDate],
            default          => [null, null],
        };
    }

    private function resolveNeededRelations(array $fields, array $usedKeys): array
    {
        $needed = [];
        foreach ($usedKeys as $key) {
            if (!is_string($key) || !isset($fields[$key])) {
                continue;
            }
            if (!empty($fields[$key]['relation'])) {
                $needed[$fields[$key]['relation']] = true;
            }
        }

        return array_keys($needed);
    }

    private function requireField(array $fields, string $key, string $context): array
    {
        if (!isset($fields[$key])) {
            throw ValidationException::withMessages([
                $context => ["Invalid field '{$key}' for selected module."],
            ]);
        }

        return $fields[$key];
    }

    private function safeAlias(string $key): string
    {
        return preg_replace('/[^a-zA-Z0-9_]/', '_', $key);
    }
}
