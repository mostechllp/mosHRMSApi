<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsBankAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BankAccountApiController extends ApiController
{
    private const VALID_ACCOUNT_TYPES = [
        'bank',
        'credit_card',
    ];

    private const VALID_SORT_COLUMNS = [
        'id',
        'account_name',
        'account_type',
        'bank_name',
        'currency',
        'is_primary',
        'is_active',
        'created_at',
        'updated_at',
    ];

    /**
     * List bank and credit card accounts with filtering, search, sorting, and pagination.
     */
    public function index(Request $request): JsonResponse
    {
        $this->normalizeRequestInputs($request);

        $user = auth('api')->user();
        $query = AccountsBankAccount::with([
            'users:id,username,email',
            'creator:id,username,email',
            'updater:id,username,email',
        ]);
        $this->scopeCompany($query, $user);

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('account_name', 'like', "%{$search}%")
                    ->orWhere('account_code', 'like', "%{$search}%")
                    ->orWhere('account_number', 'like', "%{$search}%")
                    ->orWhere('bank_name', 'like', "%{$search}%")
                    ->orWhere('ifsc', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if ($request->filled('account_type') && strtolower((string) $request->input('account_type')) !== 'all') {
            $query->where('account_type', $request->input('account_type'));
        }

        if ($request->filled('currency')) {
            $query->where('currency', strtoupper((string) $request->input('currency')));
        }

        if ($request->has('is_active') && $request->input('is_active') !== null && $request->input('is_active') !== '') {
            $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        if ($request->has('is_primary') && $request->input('is_primary') !== null && $request->input('is_primary') !== '') {
            $query->where('is_primary', filter_var($request->input('is_primary'), FILTER_VALIDATE_BOOLEAN));
        }

        $sortBy = (string) $request->input('sort_by', '');
        $sortOrder = strtolower((string) $request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';

        if (in_array($sortBy, self::VALID_SORT_COLUMNS, true)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderByDesc('is_primary')->orderByDesc('id');
        }

        $perPage = max(1, min(100, (int) $request->input('per_page', 15)));

        return $this->success($query->paginate($perPage));
    }

    /**
     * Create a new bank or credit card account.
     */
    public function store(Request $request): JsonResponse
    {
        $this->normalizeRequestInputs($request);

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $validated = $request->validate($this->validationRules($companyId, isUpdate: false));

        $bankAccount = DB::transaction(function () use ($validated, $user, $companyId) {
            $isPrimary = (bool) ($validated['is_primary'] ?? false);

            if ($isPrimary) {
                $this->resetPrimaryAccounts($companyId);
            }

            $bankAccount = AccountsBankAccount::create([
                'company_id' => $companyId,
                'account_type' => $validated['account_type'],
                'account_name' => $validated['account_name'],
                'account_code' => $validated['account_code'] ?? null,
                'currency' => strtoupper($validated['currency']),
                'account_number' => $validated['account_number'] ?? null,
                'bank_name' => $validated['bank_name'] ?? null,
                'ifsc' => isset($validated['ifsc']) ? strtoupper($validated['ifsc']) : null,
                'description' => $validated['description'] ?? null,
                'is_primary' => $isPrimary,
                'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true,
                'created_by' => $user?->id,
                'updated_by' => $user?->id,
            ]);

            if (!empty($validated['user_ids'])) {
                $bankAccount->users()->sync(array_values(array_unique($validated['user_ids'])));
            }

            return $bankAccount->load([
                'users:id,username,email',
                'creator:id,username,email',
                'updater:id,username,email',
            ]);
        });

        return $this->success($bankAccount, 'Bank account created successfully', 201);
    }

    /**
     * Display a single bank or credit card account.
     */
    public function show($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsBankAccount::with([
            'users:id,username,email',
            'creator:id,username,email',
            'updater:id,username,email',
        ]);
        $this->scopeCompany($query, $user);

        $bankAccount = $query->find($id);
        if (!$bankAccount) {
            return $this->error('Bank account not found', 404);
        }

        return $this->success($bankAccount);
    }

    /**
     * Update an existing bank or credit card account.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsBankAccount::query();
        $this->scopeCompany($query, $user);

        $bankAccount = $query->find($id);
        if (!$bankAccount) {
            return $this->error('Bank account not found', 404);
        }

        $this->normalizeRequestInputs($request);
        $companyId = $bankAccount->company_id ?? $user?->company_id;

        $validated = $request->validate($this->validationRules($companyId, isUpdate: true));

        $bankAccount = DB::transaction(function () use ($bankAccount, $validated, $user, $companyId) {
            $isPrimary = array_key_exists('is_primary', $validated)
                ? (bool) $validated['is_primary']
                : $bankAccount->is_primary;

            if (!empty($validated['is_primary'])) {
                $this->resetPrimaryAccounts($companyId, $bankAccount->id);
            }

            $updateData = [
                'updated_by' => $user?->id,
                'is_primary' => $isPrimary,
            ];

            $directFields = [
                'account_type',
                'account_name',
                'account_code',
                'account_number',
                'bank_name',
                'description',
            ];

            foreach ($directFields as $field) {
                if (array_key_exists($field, $validated)) {
                    $updateData[$field] = $validated[$field];
                }
            }

            if (array_key_exists('currency', $validated)) {
                $updateData['currency'] = strtoupper($validated['currency']);
            }

            if (array_key_exists('ifsc', $validated)) {
                $updateData['ifsc'] = isset($validated['ifsc']) ? strtoupper($validated['ifsc']) : null;
            }

            if (array_key_exists('is_active', $validated)) {
                $updateData['is_active'] = (bool) $validated['is_active'];
            }

            $bankAccount->update($updateData);

            if (array_key_exists('user_ids', $validated)) {
                $userIds = is_array($validated['user_ids'])
                    ? array_values(array_unique($validated['user_ids']))
                    : [];
                $bankAccount->users()->sync($userIds);
            }

            return $bankAccount->fresh([
                'users:id,username,email',
                'creator:id,username,email',
                'updater:id,username,email',
            ]);
        });

        return $this->success($bankAccount, 'Bank account updated successfully');
    }

    /**
     * Soft-delete a bank or credit card account.
     */
    public function destroy($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsBankAccount::query();
        $this->scopeCompany($query, $user);

        $bankAccount = $query->find($id);
        if (!$bankAccount) {
            return $this->error('Bank account not found', 404);
        }

        $bankAccount->update(['updated_by' => $user?->id]);
        $bankAccount->delete();

        return $this->success(null, 'Bank account deleted successfully');
    }

    /**
     * Toggle or update the active status of a bank account.
     */
    public function updateStatus(Request $request, $id): JsonResponse
    {
        $this->normalizeRequestInputs($request);

        $user = auth('api')->user();
        $query = AccountsBankAccount::query();
        $this->scopeCompany($query, $user);

        $bankAccount = $query->find($id);
        if (!$bankAccount) {
            return $this->error('Bank account not found', 404);
        }

        $validated = $request->validate([
            'is_active' => 'required|boolean',
        ]);

        $bankAccount->update([
            'is_active' => (bool) $validated['is_active'],
            'updated_by' => $user?->id,
        ]);

        return $this->success(
            $bankAccount->fresh(['users:id,username,email', 'creator:id,username,email', 'updater:id,username,email']),
            'Bank account status updated successfully'
        );
    }

    /**
     * Mark a bank or credit card account as the primary account for the company.
     */
    public function setPrimary($id): JsonResponse
    {
        $user = auth('api')->user();
        $query = AccountsBankAccount::query();
        $this->scopeCompany($query, $user);

        $bankAccount = $query->find($id);
        if (!$bankAccount) {
            return $this->error('Bank account not found', 404);
        }

        $companyId = $bankAccount->company_id ?? $user?->company_id;

        DB::transaction(function () use ($bankAccount, $user, $companyId) {
            $this->resetPrimaryAccounts($companyId, $bankAccount->id);

            $bankAccount->update([
                'is_primary' => true,
                'updated_by' => $user?->id,
            ]);
        });

        return $this->success(
            $bankAccount->fresh(['users:id,username,email', 'creator:id,username,email', 'updater:id,username,email']),
            'Primary bank account updated successfully'
        );
    }

    /**
     * Build shared validation rules for store and update.
     */
    private function validationRules(?int $companyId, bool $isUpdate): array
    {
        $userExistsRule = Rule::exists('users', 'id');
        if ($companyId) {
            $userExistsRule = $userExistsRule->where(function ($query) use ($companyId) {
                $query->where('company_id', $companyId);
            });
        }

        $requiredOrSometimes = $isUpdate ? ['sometimes', 'required'] : ['required'];

        return [
            'account_type' => [...$requiredOrSometimes, Rule::in(self::VALID_ACCOUNT_TYPES)],
            'account_name' => [...$requiredOrSometimes, 'string', 'max:255'],
            'account_code' => 'nullable|string|max:100',
            'currency' => [...$requiredOrSometimes, 'string', 'max:20'],
            'account_number' => 'nullable|string|max:100',
            'bank_name' => 'nullable|string|max:255',
            'ifsc' => 'nullable|string|max:20',
            'user_ids' => 'nullable|array',
            'user_ids.*' => ['integer', $userExistsRule],
            'description' => 'nullable|string|max:500',
            'is_primary' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
        ];
    }

    /**
     * Reset is_primary on all other accounts in the same company scope.
     */
    private function resetPrimaryAccounts(?int $companyId, ?int $exceptId = null): void
    {
        AccountsBankAccount::query()
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->where('is_primary', true)
            ->update(['is_primary' => false]);
    }

    /**
     * Scope query to the authenticated user's company (plus global/null records).
     */
    private function scopeCompany($query, $user): void
    {
        if ($user && $user->company_id) {
            $query->where(function ($q) use ($user) {
                $q->where('company_id', $user->company_id)->orWhereNull('company_id');
            });
        }
    }

    /**
     * Normalize camelCase / UI payload aliases to snake_case.
     */
    private function normalizeRequestInputs(Request $request): void
    {
        $aliases = [
            'accountType' => 'account_type',
            'accountName' => 'account_name',
            'accountCode' => 'account_code',
            'accountNumber' => 'account_number',
            'bankName' => 'bank_name',
            'ifscCode' => 'ifsc',
            'userIds' => 'user_ids',
            'users' => 'user_ids',
            'notes' => 'description',
            'isPrimary' => 'is_primary',
            'isActive' => 'is_active',
        ];

        $merged = [];
        foreach ($aliases as $alias => $snake) {
            if ($request->has($alias) && !$request->has($snake)) {
                $merged[$snake] = $request->input($alias);
            }
        }

        $rawType = $merged['account_type'] ?? $request->input('account_type');
        if (is_string($rawType)) {
            $normalizedType = strtolower(str_replace([' ', '-'], '_', trim($rawType)));
            if (in_array($normalizedType, self::VALID_ACCOUNT_TYPES, true)) {
                $merged['account_type'] = $normalizedType;
            }
        }

        if (!empty($merged)) {
            $request->merge($merged);
        }
    }
}
