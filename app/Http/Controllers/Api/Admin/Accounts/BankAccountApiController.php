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

    /**
     * Create a new bank or credit card account.
     */
    public function store(Request $request): JsonResponse
    {
        $this->normalizeRequestInputs($request);

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $userExistsRule = Rule::exists('users', 'id');
        if ($companyId) {
            $userExistsRule = $userExistsRule->where(function ($query) use ($companyId) {
                $query->where('company_id', $companyId);
            });
        }

        $validated = $request->validate([
            'account_type' => ['required', Rule::in(self::VALID_ACCOUNT_TYPES)],
            'account_name' => 'required|string|max:255',
            'account_code' => 'nullable|string|max:100',
            'currency' => 'required|string|max:20',
            'account_number' => 'nullable|string|max:100',
            'bank_name' => 'nullable|string|max:255',
            'ifsc' => 'nullable|string|max:20',
            'user_ids' => 'nullable|array',
            'user_ids.*' => ['integer', $userExistsRule],
            'description' => 'nullable|string|max:500',
            'is_primary' => 'nullable|boolean',
        ]);

        $bankAccount = DB::transaction(function () use ($validated, $user, $companyId) {
            $isPrimary = (bool) ($validated['is_primary'] ?? false);

            if ($isPrimary) {
                AccountsBankAccount::query()
                    ->when($companyId, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
                    ->where('is_primary', true)
                    ->update(['is_primary' => false]);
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
                'is_active' => true,
                'created_by' => $user?->id,
                'updated_by' => $user?->id,
            ]);

            if (!empty($validated['user_ids'])) {
                $bankAccount->users()->sync(array_values(array_unique($validated['user_ids'])));
            }

            return $bankAccount->load('users:id,username,email');
        });

        return $this->success($bankAccount, 'Bank account created successfully', 201);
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
