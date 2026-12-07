<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsBulkUpdateLog;
use App\Models\AccountsBulkUpdateLogItem;
use App\Models\AccountsChartOfAccount;
use App\Models\AccountsCustomer;
use App\Models\AccountsManualJournal;
use App\Models\AccountsManualJournalActivityLog;
use App\Models\AccountsManualJournalLine;
use App\Models\AccountsVendor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BulkUpdateApiController extends ApiController
{
    private const TRANSACTION_TYPES = [
        ['key' => 'manual_journal', 'label' => 'Manual Journal'],
        ['key' => 'invoice',        'label' => 'Invoice'],
        ['key' => 'credit_note',    'label' => 'Credit Note'],
        ['key' => 'purchase_order', 'label' => 'Purchase Order'],
        ['key' => 'expense',        'label' => 'Expense'],
        ['key' => 'bill',           'label' => 'Bill'],
        ['key' => 'vendor_credit',  'label' => 'Vendor Credit'],
    ];

    /**
     * Return dropdown options for filtering & bulk-updating accounts.
     */
    public function formOptions(): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $accountsQuery = AccountsChartOfAccount::query()->where('status', 'active');
        $this->applyCompanyScope($accountsQuery, $companyId);
        $accounts = $accountsQuery
            ->orderBy('account_category')
            ->orderBy('account_type')
            ->orderBy('account_name')
            ->get(['id', 'account_name', 'account_code', 'account_type', 'account_category', 'balance']);

        $customersQuery = AccountsCustomer::query();
        $this->applyCompanyScope($customersQuery, $companyId);
        $customers = $customersQuery
            ->orderBy('display_name')
            ->get(['id', 'display_name', 'company_name', 'first_name', 'last_name'])
            ->map(function (AccountsCustomer $c) {
                $name = $c->display_name
                    ?: ($c->company_name ?: trim(($c->first_name ?? '') . ' ' . ($c->last_name ?? '')));
                return [
                    'id'    => $c->id,
                    'type'  => 'customer',
                    'name'  => $name,
                    'label' => $name,
                ];
            })
            ->filter(fn ($c) => $c['name'] !== '')
            ->values();

        $vendorsQuery = AccountsVendor::query();
        $this->applyCompanyScope($vendorsQuery, $companyId);
        $vendors = $vendorsQuery
            ->orderBy('name')
            ->get(['id', 'name', 'company_name'])
            ->map(function (AccountsVendor $v) {
                $name = $v->name ?: $v->company_name;
                return [
                    'id'    => $v->id,
                    'type'  => 'vendor',
                    'name'  => $name,
                    'label' => $name,
                ];
            })
            ->filter(fn ($v) => $v['name'] !== '')
            ->values();

        return $this->success([
            'accounts' => $accounts->map(fn (AccountsChartOfAccount $a) => [
                'id'               => $a->id,
                'name'             => $a->account_name,
                'account_name'     => $a->account_name,
                'account_code'     => $a->account_code,
                'account_type'     => $a->account_type,
                'account_category' => $a->account_category,
                'balance'          => (float) $a->balance,
            ])->values(),
            'contacts' => [
                'customers' => $customers,
                'vendors'   => $vendors,
                'all'       => $customers->concat($vendors)->values(),
            ],
            'transaction_types' => self::TRANSACTION_TYPES,
        ]);
    }

    /**
     * Filter transactions matching the selected source account and optional criteria.
     */
    public function filter(Request $request): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;

        $normalized = [
            'account_id'        => $request->input('account_id', $request->input('accountId')),
            'account'           => trim((string) $request->input('account', $request->input('account_name', ''))),
            'contact'           => trim((string) $request->input('contact', $request->input('contact_name', ''))),
            'start_date'        => $request->input('start_date', $request->input('startDate')) ?: null,
            'end_date'          => $request->input('end_date', $request->input('endDate')) ?: null,
            'min_amount'        => $request->input('min_amount', $request->input('minAmount')),
            'max_amount'        => $request->input('max_amount', $request->input('maxAmount')),
            'transaction_types' => $request->input('transaction_types', []),
        ];

        $validated = validator($normalized, [
            'account_id'        => 'nullable|integer',
            'account'           => 'nullable|string|max:255',
            'contact'           => 'nullable|string|max:255',
            'start_date'        => 'nullable|date',
            'end_date'          => 'nullable|date|after_or_equal:start_date',
            'min_amount'        => 'nullable|numeric|min:0',
            'max_amount'        => 'nullable|numeric|min:0',
            'transaction_types' => 'nullable|array',
        ])->validate();

        if (
            $validated['min_amount'] !== null &&
            $validated['min_amount'] !== '' &&
            $validated['max_amount'] !== null &&
            $validated['max_amount'] !== '' &&
            (float) $validated['max_amount'] < (float) $validated['min_amount']
        ) {
            return $this->error('Maximum amount must be greater than or equal to minimum amount.', 422);
        }

        $sourceAccount = $this->resolveAccount($validated['account_id'], $validated['account'], $companyId);
        if (!$sourceAccount) {
            return $this->error('Please select a valid account to filter transactions.', 422);
        }

        $allowedTypes = !empty($validated['transaction_types'])
            ? array_map('strtolower', $validated['transaction_types'])
            : array_column(self::TRANSACTION_TYPES, 'key');

        $transactions = collect();

        // 1. Manual Journal lines
        if (in_array('manual_journal', $allowedTypes, true)) {
            $transactions = $transactions->concat(
                $this->queryManualJournalLines($sourceAccount, $validated, $companyId)
            );
        }

        // Sort newest first
        $sorted = $transactions
            ->sortByDesc(fn (array $t) => ($t['date'] ?? '') . '_' . str_pad((string) ($t['line_id'] ?? $t['transaction_id']), 10, '0', STR_PAD_LEFT))
            ->values();

        // Eligible destination accounts (active accounts excluding source account).
        $destQuery = AccountsChartOfAccount::query()
            ->where('status', 'active')
            ->where('id', '!=', $sourceAccount->id);
        $this->applyCompanyScope($destQuery, $companyId);
        $destinationAccounts = $destQuery
            ->orderByRaw('CASE WHEN account_category = ? THEN 0 ELSE 1 END', [$sourceAccount->account_category])
            ->orderBy('account_category')
            ->orderBy('account_type')
            ->orderBy('account_name')
            ->get(['id', 'account_name', 'account_code', 'account_type', 'account_category'])
            ->map(fn (AccountsChartOfAccount $a) => [
                'id'               => $a->id,
                'name'             => $a->account_name,
                'account_name'     => $a->account_name,
                'account_code'     => $a->account_code,
                'account_type'     => $a->account_type,
                'account_category' => $a->account_category,
                'same_category'    => $a->account_category === $sourceAccount->account_category,
            ])
            ->values();

        return $this->success([
            'source_account' => [
                'id'               => $sourceAccount->id,
                'name'             => $sourceAccount->account_name,
                'account_type'     => $sourceAccount->account_type,
                'account_category' => $sourceAccount->account_category,
                'balance'          => (float) $sourceAccount->balance,
            ],
            'applied_filters' => [
                'account_id' => $sourceAccount->id,
                'account'    => $sourceAccount->account_name,
                'contact'    => $validated['contact'],
                'start_date' => $validated['start_date'],
                'end_date'   => $validated['end_date'],
                'min_amount' => $validated['min_amount'] !== null && $validated['min_amount'] !== '' ? (float) $validated['min_amount'] : null,
                'max_amount' => $validated['max_amount'] !== null && $validated['max_amount'] !== '' ? (float) $validated['max_amount'] : null,
            ],
            'transactions'         => $sorted,
            'total_count'          => $sorted->count(),
            'total_amount'         => round((float) $sorted->sum('amount'), 2),
            'destination_accounts' => $destinationAccounts,
        ]);
    }

    /**
     * Execute bulk account re-assignment on selected transactions with atomic Chart of Accounts recalculation.
     */
    public function execute(Request $request): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $normalized = [
            'source_account_id'      => $request->input('source_account_id', $request->input('sourceAccountId')),
            'source_account'         => trim((string) $request->input('source_account', $request->input('sourceAccount', ''))),
            'destination_account_id' => $request->input('destination_account_id', $request->input('destinationAccountId')),
            'destination_account'    => trim((string) $request->input('destination_account', $request->input('destinationAccount', ''))),
            'transactions'           => $request->input('transactions', []),
            'filters'                => $request->input('filters', null),
        ];

        $validated = validator($normalized, [
            'source_account_id'                 => 'nullable|integer',
            'source_account'                    => 'nullable|string|max:255',
            'destination_account_id'            => 'nullable|integer',
            'destination_account'               => 'nullable|string|max:255',
            'transactions'                      => 'required|array|min:1',
            'transactions.*.transaction_type'   => 'required|string|max:40',
            'transactions.*.transaction_id'     => 'required|integer',
            'transactions.*.line_id'            => 'nullable|integer',
            'filters'                           => 'nullable|array',
        ])->validate();

        $sourceAccount = $this->resolveAccount($validated['source_account_id'], $validated['source_account'], $companyId);
        if (!$sourceAccount) {
            return $this->error('Source account not found.', 422);
        }

        $destinationAccount = $this->resolveAccount($validated['destination_account_id'], $validated['destination_account'], $companyId);
        if (!$destinationAccount) {
            return $this->error('Please select a valid destination account.', 422);
        }

        if ($destinationAccount->status !== 'active') {
            return $this->error("Destination account '{$destinationAccount->account_name}' is inactive.", 422);
        }

        if ($sourceAccount->id === $destinationAccount->id) {
            return $this->error('Destination account must be different from the source account.', 422);
        }

        $result = DB::transaction(function () use ($sourceAccount, $destinationAccount, $validated, $user, $companyId) {
            // Lock accounts in deterministic ID order to avoid deadlocks.
            $lockIds = [$sourceAccount->id, $destinationAccount->id];
            sort($lockIds);
            $lockedAccounts = AccountsChartOfAccount::whereIn('id', $lockIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $src = $lockedAccounts->get($sourceAccount->id);
            $dst = $lockedAccounts->get($destinationAccount->id);

            $log = AccountsBulkUpdateLog::create([
                'company_id'               => $companyId,
                'source_account_id'        => $src->id,
                'source_account_name'      => $src->account_name,
                'destination_account_id'   => $dst->id,
                'destination_account_name' => $dst->account_name,
                'filters'                  => $validated['filters'],
                'affected_count'           => 0,
                'total_amount'             => 0,
                'status'                   => 'completed',
                'performed_by'             => $user?->id,
            ]);

            $updatedCount = 0;
            $totalAmount = 0.0;
            $touchedJournals = [];

            foreach ($validated['transactions'] as $item) {
                $type = strtolower((string) $item['transaction_type']);

                if ($type === 'manual_journal') {
                    $lineId = $item['line_id'] ?? null;
                    $journalId = (int) $item['transaction_id'];

                    $lineQuery = AccountsManualJournalLine::query()
                        ->where('journal_id', $journalId)
                        ->where(function ($q) use ($src) {
                            $q->where('account_id', $src->id)
                                ->orWhere(function ($q2) use ($src) {
                                    $q2->whereNull('account_id')
                                        ->where('account_name', $src->account_name);
                                });
                        });

                    if ($lineId) {
                        $lineQuery->where('id', (int) $lineId);
                    }

                    $line = $lineQuery->lockForUpdate()->first();
                    if (!$line) {
                        continue;
                    }

                    $journal = AccountsManualJournal::query()
                        ->where('id', $journalId)
                        ->when($companyId, function ($q) use ($companyId) {
                            $q->where(function ($inner) use ($companyId) {
                                $inner->where('company_id', $companyId)->orWhereNull('company_id');
                            });
                        })
                        ->first();

                    if (!$journal) {
                        continue;
                    }

                    $baseDebit = (float) $line->base_debit;
                    $baseCredit = (float) $line->base_credit;
                    $lineAmount = max((float) $line->debit, (float) $line->credit);

                    // Re-post balance impact on Chart of Accounts if the journal is published.
                    if ($journal->status === 'published') {
                        $src->balance = round((float) $src->balance + $this->computeBalanceDelta($src->account_category, $baseDebit, $baseCredit, -1), 2);
                        $dst->balance = round((float) $dst->balance + $this->computeBalanceDelta($dst->account_category, $baseDebit, $baseCredit, 1), 2);
                    }

                    $line->update([
                        'account_id'   => $dst->id,
                        'account_name' => $dst->account_name,
                    ]);

                    AccountsBulkUpdateLogItem::create([
                        'bulk_update_log_id' => $log->id,
                        'transaction_type'   => 'manual_journal',
                        'transaction_id'     => $journal->id,
                        'line_id'            => $line->id,
                        'transaction_number' => $journal->journal_number,
                        'transaction_date'   => $journal->journal_date?->toDateString(),
                        'contact_name'       => $line->contact_name,
                        'amount'             => $lineAmount,
                        'base_debit'         => $baseDebit,
                        'base_credit'        => $baseCredit,
                    ]);

                    $touchedJournals[$journal->id] = $journal;
                    $updatedCount++;
                    $totalAmount += $lineAmount;
                }
            }

            if ($updatedCount === 0) {
                $log->delete();
                return null;
            }

            $src->save();
            $dst->save();

            // Log activity on every modified manual journal.
            foreach ($touchedJournals as $journal) {
                AccountsManualJournalActivityLog::create([
                    'journal_id'   => $journal->id,
                    'action'       => 'updated',
                    'description'  => "Bulk updated account from '{$src->account_name}' to '{$dst->account_name}'.",
                    'performed_by' => $user?->id,
                    'created_at'   => now(),
                ]);
            }

            $log->update([
                'affected_count' => $updatedCount,
                'total_amount'   => round($totalAmount, 2),
            ]);

            return [
                'log'                 => $log->fresh(['items', 'actor:id,username']),
                'source_account'      => [
                    'id'      => $src->id,
                    'name'    => $src->account_name,
                    'balance' => (float) $src->balance,
                ],
                'destination_account' => [
                    'id'      => $dst->id,
                    'name'    => $dst->account_name,
                    'balance' => (float) $dst->balance,
                ],
            ];
        });

        if (!$result) {
            return $this->error('No matching transactions were eligible for update. They may have already been updated.', 422);
        }

        return $this->success(
            [
                'batch'               => $this->formatLog($result['log'], true),
                'source_account'      => $result['source_account'],
                'destination_account' => $result['destination_account'],
            ],
            "Successfully updated {$result['log']->affected_count} transaction(s) from '{$result['source_account']['name']}' to '{$result['destination_account']['name']}'."
        );
    }

    /**
     * List past bulk update audit batches.
     */
    public function history(Request $request): JsonResponse
    {
        $request->validate([
            'per_page' => 'nullable|integer|min:1|max:200',
        ]);

        $companyId = auth('api')->user()?->company_id;

        $query = AccountsBulkUpdateLog::query()
            ->with('actor:id,username')
            ->latest('id');
        $this->applyCompanyScope($query, $companyId);

        $perPage = max(1, (int) $request->input('per_page', 20));
        $paginated = $query->paginate($perPage);

        $paginated->getCollection()->transform(fn (AccountsBulkUpdateLog $log) => $this->formatLog($log));

        return $this->success([
            'logs'       => $paginated->items(),
            'pagination' => [
                'current_page' => $paginated->currentPage(),
                'last_page'    => $paginated->lastPage(),
                'per_page'     => $paginated->perPage(),
                'total'        => $paginated->total(),
            ],
        ]);
    }

    /**
     * Show a single bulk update audit batch with all affected transaction items.
     */
    public function showHistory(AccountsBulkUpdateLog $bulkUpdateLog): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;
        if ($companyId && $bulkUpdateLog->company_id && (int) $bulkUpdateLog->company_id !== (int) $companyId) {
            return $this->error('Bulk update log not found.', 404);
        }

        $bulkUpdateLog->load(['items', 'actor:id,username']);

        return $this->success($this->formatLog($bulkUpdateLog, true));
    }

    /* =====================================================================
     * Internal Helpers
     * ===================================================================== */

    /**
     * Query matching manual journal lines for the bulk update filter.
     */
    private function queryManualJournalLines(
        AccountsChartOfAccount $sourceAccount,
        array $filters,
        ?int $companyId
    ) {
        $query = AccountsManualJournalLine::query()
            ->join('accounts_manual_journals as j', 'j.id', '=', 'accounts_manual_journal_lines.journal_id')
            ->whereNull('j.deleted_at')
            ->where(function ($q) use ($sourceAccount) {
                $q->where('accounts_manual_journal_lines.account_id', $sourceAccount->id)
                    ->orWhere(function ($q2) use ($sourceAccount) {
                        $q2->whereNull('accounts_manual_journal_lines.account_id')
                            ->where('accounts_manual_journal_lines.account_name', $sourceAccount->account_name);
                    });
            });

        if ($companyId) {
            $query->where(function ($q) use ($companyId) {
                $q->where('j.company_id', $companyId)->orWhereNull('j.company_id');
            });
        }

        if (!empty($filters['contact'])) {
            $contact = $filters['contact'];
            $query->where('accounts_manual_journal_lines.contact_name', 'like', "%{$contact}%");
        }

        if (!empty($filters['start_date'])) {
            $query->whereDate('j.journal_date', '>=', $filters['start_date']);
        }

        if (!empty($filters['end_date'])) {
            $query->whereDate('j.journal_date', '<=', $filters['end_date']);
        }

        if ($filters['min_amount'] !== null && $filters['min_amount'] !== '') {
            $min = (float) $filters['min_amount'];
            $query->whereRaw('GREATEST(accounts_manual_journal_lines.debit, accounts_manual_journal_lines.credit) >= ?', [$min]);
        }

        if ($filters['max_amount'] !== null && $filters['max_amount'] !== '') {
            $max = (float) $filters['max_amount'];
            $query->whereRaw('GREATEST(accounts_manual_journal_lines.debit, accounts_manual_journal_lines.credit) <= ?', [$max]);
        }

        return $query
            ->select([
                'accounts_manual_journal_lines.id as line_id',
                'accounts_manual_journal_lines.journal_id as transaction_id',
                'accounts_manual_journal_lines.account_id',
                'accounts_manual_journal_lines.account_name',
                'accounts_manual_journal_lines.description',
                'accounts_manual_journal_lines.contact_name',
                'accounts_manual_journal_lines.debit',
                'accounts_manual_journal_lines.credit',
                'accounts_manual_journal_lines.base_debit',
                'accounts_manual_journal_lines.base_credit',
                'j.journal_number',
                'j.journal_date',
                'j.reference_number',
                'j.currency_code',
                'j.status',
            ])
            ->get()
            ->map(function ($row) {
                $debit = (float) $row->debit;
                $credit = (float) $row->credit;
                $amount = max($debit, $credit);
                $baseAmount = max((float) $row->base_debit, (float) $row->base_credit);

                return [
                    'key'                    => "manual_journal:{$row->transaction_id}:{$row->line_id}",
                    'transaction_type'       => 'manual_journal',
                    'transaction_type_label' => 'Manual Journal',
                    'transaction_id'         => (int) $row->transaction_id,
                    'line_id'                => (int) $row->line_id,
                    'date'                   => is_string($row->journal_date) ? substr($row->journal_date, 0, 10) : (string) $row->journal_date,
                    'transaction_number'     => $row->journal_number,
                    'reference_number'       => $row->reference_number ?? '',
                    'contact_name'           => $row->contact_name ?? '',
                    'account_id'             => $row->account_id ? (int) $row->account_id : null,
                    'account_name'           => $row->account_name,
                    'description'            => $row->description ?? '',
                    'currency_code'          => $row->currency_code ?? 'INR',
                    'debit'                  => round($debit, 2),
                    'credit'                 => round($credit, 2),
                    'amount'                 => round($amount, 2),
                    'base_amount'            => round($baseAmount, 2),
                    'status'                 => $row->status === 'published' ? 'Published' : 'Draft',
                ];
            });
    }

    /**
     * Compute balance delta for an account category.
     *
     * Normal debit accounts (asset, expense):   +(debit - credit) * direction
     * Normal credit accounts (liability, equity, income): +(credit - debit) * direction
     */
    private function computeBalanceDelta(string $category, float $baseDebit, float $baseCredit, int $direction): float
    {
        $isDebitNormal = in_array($category, ['asset', 'expense'], true);
        $delta = $isDebitNormal ? ($baseDebit - $baseCredit) : ($baseCredit - $baseDebit);

        return $delta * $direction;
    }

    private function resolveAccount(mixed $accountId, string $accountName, ?int $companyId): ?AccountsChartOfAccount
    {
        if ($accountId !== null && $accountId !== '' && is_numeric($accountId)) {
            $query = AccountsChartOfAccount::query()->where('id', (int) $accountId);
            $this->applyCompanyScope($query, $companyId);
            $found = $query->first();
            if ($found) {
                return $found;
            }
        }

        if ($accountName !== '') {
            $query = AccountsChartOfAccount::query()->where('account_name', $accountName);
            $this->applyCompanyScope($query, $companyId);
            return $query->first();
        }

        return null;
    }

    private function applyCompanyScope($query, ?int $companyId): void
    {
        if ($companyId) {
            $query->where(function ($q) use ($companyId) {
                $q->where('company_id', $companyId)->orWhereNull('company_id');
            });
        }
    }

    private function formatLog(AccountsBulkUpdateLog $log, bool $includeItems = false): array
    {
        $data = [
            'id'                       => $log->id,
            'source_account_id'        => $log->source_account_id,
            'source_account_name'      => $log->source_account_name,
            'destination_account_id'   => $log->destination_account_id,
            'destination_account_name' => $log->destination_account_name,
            'filters'                  => $log->filters,
            'affected_count'           => (int) $log->affected_count,
            'total_amount'             => (float) $log->total_amount,
            'status'                   => $log->status,
            'performed_by'             => $log->relationLoaded('actor') ? ($log->actor?->username ?? 'System') : 'System',
            'created_at'               => $log->created_at?->toISOString(),
        ];

        if ($includeItems && $log->relationLoaded('items')) {
            $data['items'] = $log->items->map(fn (AccountsBulkUpdateLogItem $i) => [
                'id'                 => $i->id,
                'transaction_type'   => $i->transaction_type,
                'transaction_id'     => $i->transaction_id,
                'line_id'            => $i->line_id,
                'transaction_number' => $i->transaction_number,
                'transaction_date'   => $i->transaction_date?->toDateString(),
                'contact_name'       => $i->contact_name,
                'amount'             => (float) $i->amount,
                'base_debit'         => (float) $i->base_debit,
                'base_credit'        => (float) $i->base_credit,
            ])->values();
        }

        return $data;
    }
}
