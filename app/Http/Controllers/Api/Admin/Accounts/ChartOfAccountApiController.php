<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsChartOfAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ChartOfAccountApiController extends ApiController
{
    /**
     * Standard account types mapped to their top-level accounting category.
     */
    private const ACCOUNT_TYPE_MAP = [
        // Assets
        'Other Asset'              => 'asset',
        'Other Current Asset'      => 'asset',
        'Cash'                     => 'asset',
        'Bank'                     => 'asset',
        'Fixed Asset'              => 'asset',
        'Stock'                    => 'asset',
        'Accounts Receivable'      => 'asset',
        'Payment Clearing'         => 'asset',

        // Liabilities
        'Other Current Liability'  => 'liability',
        'Credit Card'              => 'liability',
        'Long Term Liability'      => 'liability',
        'Non Current Liability'    => 'liability',
        'Other Liability'          => 'liability',
        'Accounts Payable'         => 'liability',
        'Overseas Tax Payable'     => 'liability',

        // Equity
        'Equity'                   => 'equity',

        // Income
        'Income'                   => 'income',
        'Other Income'             => 'income',

        // Expenses
        'Expense'                  => 'expense',
        'Cost Of Goods Sold'       => 'expense',
        'Other Expense'            => 'expense',
    ];

    /**
     * Default chart of accounts seeded automatically when a company has no accounts yet.
     */
    private const DEFAULT_ACCOUNTS = [
        // Assets
        ['account_name' => 'TDS Receivable',              'account_type' => 'Other Current Asset',     'is_system' => true],
        ['account_name' => 'Advance Tax',                 'account_type' => 'Other Current Asset',     'is_system' => true],
        ['account_name' => 'Prepaid Expenses',            'account_type' => 'Other Current Asset',     'is_system' => true],
        ['account_name' => 'Employee Advance',            'account_type' => 'Other Current Asset',     'is_system' => true],
        ['account_name' => 'Petty Cash',                  'account_type' => 'Cash',                    'is_system' => true],
        ['account_name' => 'Undeposited Funds',           'account_type' => 'Cash',                    'is_system' => true],
        ['account_name' => 'Accounts Receivable',         'account_type' => 'Accounts Receivable',     'is_system' => true],
        ['account_name' => 'Furniture and Equipment',     'account_type' => 'Fixed Asset',             'is_system' => false],
        ['account_name' => 'Inventory Asset',             'account_type' => 'Stock',                   'is_system' => true],

        // Liabilities
        ['account_name' => 'TDS Payable',                 'account_type' => 'Other Current Liability', 'is_system' => true],
        ['account_name' => 'Tax Payable',                 'account_type' => 'Other Current Liability', 'is_system' => true],
        ['account_name' => 'Employee Reimbursements',     'account_type' => 'Other Current Liability', 'is_system' => true],
        ['account_name' => 'Opening Balance Adjustments', 'account_type' => 'Other Current Liability', 'is_system' => true],
        ['account_name' => 'Unearned Revenue',            'account_type' => 'Other Current Liability', 'is_system' => true],
        ['account_name' => 'Accounts Payable',            'account_type' => 'Accounts Payable',        'is_system' => true],

        // Equity
        ['account_name' => "Owner's Equity",              'account_type' => 'Equity',                  'is_system' => true],
        ['account_name' => 'Capital Stock',               'account_type' => 'Equity',                  'is_system' => false],
        ['account_name' => 'Drawings',                    'account_type' => 'Equity',                  'is_system' => false],
        ['account_name' => 'Retained Earnings',           'account_type' => 'Equity',                  'is_system' => true],
        ['account_name' => 'Opening Balance Offset',      'account_type' => 'Equity',                  'is_system' => true],

        // Income
        ['account_name' => 'Sales',                       'account_type' => 'Income',                  'is_system' => true],
        ['account_name' => 'General Income',              'account_type' => 'Income',                  'is_system' => true],
        ['account_name' => 'Interest Income',             'account_type' => 'Income',                  'is_system' => false],
        ['account_name' => 'Late Fee Income',             'account_type' => 'Income',                  'is_system' => false],
        ['account_name' => 'Discount',                    'account_type' => 'Income',                  'is_system' => true],
        ['account_name' => 'Shipping Charge',             'account_type' => 'Income',                  'is_system' => true],
        ['account_name' => 'Other Charges',               'account_type' => 'Income',                  'is_system' => true],

        // Expenses & COGS
        ['account_name' => 'Cost of Goods Sold',          'account_type' => 'Cost Of Goods Sold',      'is_system' => true],
        ['account_name' => 'Advertising And Marketing',   'account_type' => 'Expense',                 'is_system' => false],
        ['account_name' => 'Automobile Expense',          'account_type' => 'Expense',                 'is_system' => false],
        ['account_name' => 'Bad Debt',                    'account_type' => 'Expense',                 'is_system' => true],
        ['account_name' => 'Bank Fees and Charges',       'account_type' => 'Expense',                 'is_system' => false],
        ['account_name' => 'Consultant Expense',          'account_type' => 'Expense',                 'is_system' => false],
        ['account_name' => 'Credit Card Charges',         'account_type' => 'Expense',                 'is_system' => false],
        ['account_name' => 'Depreciation Expense',        'account_type' => 'Expense',                 'is_system' => false],
        ['account_name' => 'IT and Internet Expenses',    'account_type' => 'Expense',                 'is_system' => false],
        ['account_name' => 'Janitorial Expense',          'account_type' => 'Expense',                 'is_system' => false],
        ['account_name' => 'Lodging',                     'account_type' => 'Expense',                 'is_system' => false],
        ['account_name' => 'Meals and Entertainment',     'account_type' => 'Expense',                 'is_system' => false],
        ['account_name' => 'Office Supplies',             'account_type' => 'Expense',                 'is_system' => false],
        ['account_name' => 'Other Expenses',              'account_type' => 'Expense',                 'is_system' => true],
        ['account_name' => 'Postage',                     'account_type' => 'Expense',                 'is_system' => false],
        ['account_name' => 'Printing and Stationery',     'account_type' => 'Expense',                 'is_system' => false],
        ['account_name' => 'Purchase Discounts',          'account_type' => 'Expense',                 'is_system' => true],
        ['account_name' => 'Rent Expense',                'account_type' => 'Expense',                 'is_system' => false],
        ['account_name' => 'Repairs and Maintenance',     'account_type' => 'Expense',                 'is_system' => false],
        ['account_name' => 'Salaries and Employee Wages', 'account_type' => 'Expense',                 'is_system' => false],
        ['account_name' => 'Telephone Expense',           'account_type' => 'Expense',                 'is_system' => false],
        ['account_name' => 'Travel Expense',              'account_type' => 'Expense',                 'is_system' => false],
        ['account_name' => 'Uncategorized',               'account_type' => 'Expense',                 'is_system' => true],
        ['account_name' => 'Exchange Gain or Loss',       'account_type' => 'Other Expense',           'is_system' => true],
    ];

    /**
     * Display a listing of chart of accounts.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search'           => 'nullable|string|max:150',
            'account_type'     => ['nullable', 'string', Rule::in(array_keys(self::ACCOUNT_TYPE_MAP))],
            'account_category' => 'nullable|in:asset,liability,equity,income,expense',
            'status'           => 'nullable|in:active,inactive,all',
            'watchlist'        => 'nullable|boolean',
            'per_page'         => 'nullable|integer|min:1|max:500',
        ]);

        $user = auth('api')->user();
        $this->ensureDefaultsSeeded($user?->company_id, $user?->id);

        $query = AccountsChartOfAccount::with('parent:id,account_name,account_code')
            ->when($user && $user->company_id, function ($q) use ($user) {
                $q->where(function ($sub) use ($user) {
                    $sub->where('company_id', $user->company_id)
                        ->orWhereNull('company_id');
                });
            })
            ->orderByRaw("FIELD(account_category, 'asset', 'liability', 'equity', 'income', 'expense')")
            ->orderBy('account_type')
            ->orderBy('account_name');

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('account_name', 'like', "%{$search}%")
                    ->orWhere('account_code', 'like', "%{$search}%")
                    ->orWhere('account_type', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if ($request->filled('account_type')) {
            $query->where('account_type', $request->account_type);
        }

        if ($request->filled('account_category')) {
            $query->where('account_category', strtolower($request->account_category));
        }

        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('status', strtolower($request->status));
        }

        if ($request->has('watchlist') && $request->input('watchlist') !== '') {
            $watchlist = filter_var($request->watchlist, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($watchlist !== null) {
                $query->where('watchlist', $watchlist);
            }
        }

        if ($request->boolean('all')) {
            return $this->success($query->get());
        }

        $perPage = max(1, (int) $request->input('per_page', 100));

        return $this->success($query->paginate($perPage));
    }

    /**
     * Dropdown options for creating or editing an account.
     */
    public function formOptions(): JsonResponse
    {
        $user = auth('api')->user();
        $this->ensureDefaultsSeeded($user?->company_id, $user?->id);

        $groupedTypes = [
            'asset'     => [],
            'liability' => [],
            'equity'    => [],
            'income'    => [],
            'expense'   => [],
        ];

        foreach (self::ACCOUNT_TYPE_MAP as $type => $category) {
            $groupedTypes[$category][] = $type;
        }

        $parentAccounts = AccountsChartOfAccount::query()
            ->when($user && $user->company_id, function ($q) use ($user) {
                $q->where(function ($sub) use ($user) {
                    $sub->where('company_id', $user->company_id)
                        ->orWhereNull('company_id');
                });
            })
            ->where('status', 'active')
            ->select('id', 'account_name', 'account_code', 'account_type', 'account_category')
            ->orderBy('account_name')
            ->get();

        return $this->success([
            'account_types'   => array_keys(self::ACCOUNT_TYPE_MAP),
            'grouped_types'   => $groupedTypes,
            'parent_accounts' => $parentAccounts,
        ]);
    }

    /**
     * Store a newly created account.
     */
    public function store(Request $request): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $validated = $request->validate([
            'account_name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('accounts_chart_of_accounts', 'account_name')
                    ->where(fn ($q) => $q->where('company_id', $companyId)->whereNull('deleted_at')),
            ],
            'account_code' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('accounts_chart_of_accounts', 'account_code')
                    ->where(fn ($q) => $q->where('company_id', $companyId)->whereNull('deleted_at')),
            ],
            'account_type' => ['required', 'string', Rule::in(array_keys(self::ACCOUNT_TYPE_MAP))],
            'parent_id'    => ['nullable', 'integer', 'exists:accounts_chart_of_accounts,id'],
            'description'  => ['nullable', 'string', 'max:500'],
            'currency'     => ['nullable', 'string', 'size:3'],
            'watchlist'    => ['nullable', 'boolean'],
            'status'       => ['nullable', 'in:active,inactive'],
        ], [
            'account_name.unique' => 'An account with this name already exists.',
            'account_code.unique' => 'An account with this code already exists.',
        ]);

        if (!empty($validated['parent_id'])) {
            $parent = $this->findScopedAccount($validated['parent_id']);
            if (!$parent) {
                return $this->error('Parent account not found.', 422);
            }
            if ($parent->account_type !== $validated['account_type']) {
                return $this->error('Sub-account must have the same account type as its parent account.', 422);
            }
        }

        $account = AccountsChartOfAccount::create([
            'company_id'       => $companyId,
            'account_name'     => trim($validated['account_name']),
            'account_code'     => isset($validated['account_code']) && trim($validated['account_code']) !== ''
                ? trim($validated['account_code'])
                : null,
            'account_type'     => $validated['account_type'],
            'account_category' => self::ACCOUNT_TYPE_MAP[$validated['account_type']],
            'parent_id'        => $validated['parent_id'] ?? null,
            'description'      => isset($validated['description']) ? trim($validated['description']) : null,
            'currency'         => strtoupper($validated['currency'] ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId)),
            'balance'          => 0.00,
            'watchlist'        => (bool) ($validated['watchlist'] ?? false),
            'is_system'        => false,
            'status'           => strtolower($validated['status'] ?? 'active'),
            'created_by'       => $user?->id,
        ]);

        return $this->success(
            $account->load('parent:id,account_name,account_code'),
            'Account created successfully',
            201
        );
    }

    /**
     * Display a single account with parent and sub-accounts.
     */
    public function show($id): JsonResponse
    {
        $account = $this->findScopedAccount($id);
        if (!$account) {
            return $this->error('Account not found', 404);
        }

        return $this->success(
            $account->load([
                'parent:id,account_name,account_code',
                'children:id,parent_id,account_name,account_code,account_type,balance,status',
            ])
        );
    }

    /**
     * Update an existing account.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $account = $this->findScopedAccount($id);
        if (!$account) {
            return $this->error('Account not found', 404);
        }

        $user = auth('api')->user();
        $companyId = $account->company_id ?? $user?->company_id;

        $validated = $request->validate([
            'account_name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('accounts_chart_of_accounts', 'account_name')
                    ->ignore($account->id)
                    ->where(fn ($q) => $q->where('company_id', $companyId)->whereNull('deleted_at')),
            ],
            'account_code' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('accounts_chart_of_accounts', 'account_code')
                    ->ignore($account->id)
                    ->where(fn ($q) => $q->where('company_id', $companyId)->whereNull('deleted_at')),
            ],
            'account_type' => ['sometimes', 'required', 'string', Rule::in(array_keys(self::ACCOUNT_TYPE_MAP))],
            'parent_id'    => ['nullable', 'integer', 'exists:accounts_chart_of_accounts,id'],
            'description'  => ['nullable', 'string', 'max:500'],
            'currency'     => ['nullable', 'string', 'size:3'],
            'watchlist'    => ['nullable', 'boolean'],
            'status'       => ['nullable', 'in:active,inactive'],
        ], [
            'account_name.unique' => 'An account with this name already exists.',
            'account_code.unique' => 'An account with this code already exists.',
        ]);

        $newType = $validated['account_type'] ?? $account->account_type;

        if ($request->filled('parent_id')) {
            if ((int) $validated['parent_id'] === (int) $account->id) {
                return $this->error('An account cannot be its own parent.', 422);
            }

            $parent = $this->findScopedAccount($validated['parent_id']);
            if (!$parent) {
                return $this->error('Parent account not found.', 422);
            }
            if ($parent->account_type !== $newType) {
                return $this->error('Sub-account must have the same account type as its parent account.', 422);
            }
            if ($this->isDescendant($account->id, $parent->id)) {
                return $this->error('Cannot assign a sub-account as the parent of its own ancestor.', 422);
            }
        }

        $account->update([
            'account_name'     => isset($validated['account_name']) ? trim($validated['account_name']) : $account->account_name,
            'account_code'     => $request->has('account_code')
                ? (trim((string) $validated['account_code']) !== '' ? trim((string) $validated['account_code']) : null)
                : $account->account_code,
            'account_type'     => $newType,
            'account_category' => self::ACCOUNT_TYPE_MAP[$newType],
            'parent_id'        => $request->has('parent_id') ? $validated['parent_id'] : $account->parent_id,
            'description'      => $request->has('description')
                ? ($validated['description'] !== null ? trim($validated['description']) : null)
                : $account->description,
            'currency'         => isset($validated['currency']) ? strtoupper($validated['currency']) : $account->currency,
            'watchlist'        => $request->has('watchlist') ? (bool) $validated['watchlist'] : $account->watchlist,
            'status'           => $request->has('status') ? strtolower($validated['status']) : $account->status,
            'updated_by'       => $user?->id,
        ]);

        return $this->success(
            $account->fresh('parent:id,account_name,account_code'),
            'Account updated successfully'
        );
    }

    /**
     * Mark an account as active or inactive.
     */
    public function updateStatus(Request $request, $id): JsonResponse
    {
        $account = $this->findScopedAccount($id);
        if (!$account) {
            return $this->error('Account not found', 404);
        }

        $validated = $request->validate([
            'status' => 'required|in:active,inactive',
        ]);

        $user = auth('api')->user();

        $account->update([
            'status'     => $validated['status'],
            'updated_by' => $user?->id,
        ]);

        return $this->success($account->fresh('parent:id,account_name,account_code'), 'Account status updated successfully');
    }

    /**
     * Soft-delete a custom account (system accounts and accounts with sub-accounts are protected).
     */
    public function destroy($id): JsonResponse
    {
        $account = $this->findScopedAccount($id);
        if (!$account) {
            return $this->error('Account not found', 404);
        }

        if ($account->is_system) {
            return $this->error('Default system accounts cannot be deleted. You can mark them inactive instead.', 422);
        }

        if ($account->children()->exists()) {
            return $this->error('Cannot delete an account that has sub-accounts. Reassign or delete the sub-accounts first.', 422);
        }

        $account->delete();

        return $this->success(null, 'Account deleted successfully');
    }

    // =========================================================================
    // ── Private Helpers ──────────────────────────────────────────────────────
    // =========================================================================

    private function findScopedAccount($id): ?AccountsChartOfAccount
    {
        $user = auth('api')->user();

        return AccountsChartOfAccount::query()
            ->when($user && $user->company_id, function ($query) use ($user) {
                $query->where(function ($q) use ($user) {
                    $q->where('company_id', $user->company_id)
                        ->orWhereNull('company_id');
                });
            })
            ->find($id);
    }

    private function ensureDefaultsSeeded(?int $companyId, ?int $userId): void
    {
        $exists = AccountsChartOfAccount::withTrashed()
            ->when($companyId, function ($q) use ($companyId) {
                $q->where(function ($sub) use ($companyId) {
                    $sub->where('company_id', $companyId)
                        ->orWhereNull('company_id');
                });
            })
            ->exists();

        if ($exists) {
            return;
        }

        $now = now();
        $rows = [];
        foreach (self::DEFAULT_ACCOUNTS as $item) {
            $rows[] = [
                'company_id'       => $companyId,
                'account_name'     => $item['account_name'],
                'account_code'     => null,
                'account_type'     => $item['account_type'],
                'account_category' => self::ACCOUNT_TYPE_MAP[$item['account_type']],
                'parent_id'        => null,
                'description'      => null,
                'currency'         => \App\Models\RegionalSetting::getDefaultCurrency($companyId),
                'balance'          => 0.00,
                'watchlist'        => false,
                'is_system'        => $item['is_system'],
                'status'           => 'active',
                'created_by'       => $userId,
                'updated_by'       => null,
                'created_at'       => $now,
                'updated_at'       => $now,
            ];
        }

        AccountsChartOfAccount::insert($rows);
    }

    private function isDescendant(int $ancestorId, int $candidateParentId): bool
    {
        $current = AccountsChartOfAccount::find($candidateParentId);
        $visited = [];

        while ($current && $current->parent_id) {
            if (in_array($current->parent_id, $visited, true)) {
                break;
            }
            if ((int) $current->parent_id === $ancestorId) {
                return true;
            }
            $visited[] = $current->parent_id;
            $current = AccountsChartOfAccount::find($current->parent_id);
        }

        return false;
    }
}
