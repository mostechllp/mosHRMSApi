<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsChartOfAccount;
use App\Models\AccountsCurrencyAdjustment;
use App\Models\AccountsCustomer;
use App\Models\AccountsManualJournal;
use App\Models\AccountsManualJournalActivityLog;
use App\Models\AccountsManualJournalAttachment;
use App\Models\AccountsManualJournalLine;
use App\Models\AccountsManualJournalSetting;
use App\Models\AccountsTransactionLock;
use App\Models\AccountsVendor;
use App\Models\RegionalSetting;
use App\Services\CurrencyConversionService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ManualJournalApiController extends ApiController
{
    private const BASE_CURRENCY = 'INR';

    private const MAX_ATTACHMENTS_PER_JOURNAL = 5;

    private const REPORTING_METHODS = [
        'Accrual and Cash',
        'Accrual Only',
        'Cash Only',
    ];

    private const DEFAULT_CURRENCIES = [
        ['code' => 'INR', 'label' => 'INR- Indian Rupee',  'default_rate' => 1.000000],
        ['code' => 'USD', 'label' => 'USD- US Dollar',     'default_rate' => 84.500000],
        ['code' => 'AED', 'label' => 'AED- UAE Dirham',    'default_rate' => 25.870544],
        ['code' => 'EUR', 'label' => 'EUR- Euro',          'default_rate' => 91.200000],
        ['code' => 'GBP', 'label' => 'GBP- British Pound', 'default_rate' => 107.400000],
        ['code' => 'SAR', 'label' => 'SAR- Saudi Riyal',   'default_rate' => 22.500000],
        ['code' => 'QAR', 'label' => 'QAR- Qatari Riyal',  'default_rate' => 23.200000],
    ];

    /**
     * Display a listing of manual journals with filters and summary statistics.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status'           => 'nullable|in:all,draft,published,Draft,Published',
            'reporting_method' => ['nullable', Rule::in(array_merge(['all'], self::REPORTING_METHODS))],
            'period'           => 'nullable|in:all,today,this_week,this_month,this_quarter,this_year',
            'date_from'        => 'nullable|date',
            'date_to'          => 'nullable|date|after_or_equal:date_from',
            'search'           => 'nullable|string|max:150',
            'sort_by'          => 'nullable|in:journal_date,journal_number,total,status,created_at',
            'sort_dir'         => 'nullable|in:asc,desc',
            'per_page'         => 'nullable|integer|min:1|max:500',
        ]);

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        // Auto-publish any scheduled reverse journals whose reverse date has arrived.
        $this->publishDueReverseJournals($companyId);

        $baseQuery = AccountsManualJournal::query();
        $this->applyCompanyScope($baseQuery, $companyId);

        // Summary statistics across all journals for the company.
        $summaryRow = (clone $baseQuery)
            ->selectRaw('COUNT(*) as total_journals')
            ->selectRaw("SUM(CASE WHEN status = 'published' THEN 1 ELSE 0 END) as published_count")
            ->selectRaw("SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) as draft_count")
            ->selectRaw('COALESCE(SUM(base_total), 0) as total_amount')
            ->first();

        $query = (clone $baseQuery)->with(['lines', 'attachments', 'reversedFrom:id,journal_number', 'reverseJournal:id,journal_number,status,journal_date']);

        if ($request->filled('status') && strtolower($request->status) !== 'all') {
            $query->where('status', strtolower($request->status));
        }

        if ($request->filled('reporting_method') && $request->reporting_method !== 'all') {
            $query->where('reporting_method', $request->reporting_method);
        }

        if ($request->filled('period') && $request->period !== 'all') {
            $now = Carbon::now();
            match ($request->period) {
                'today'        => $query->whereDate('journal_date', $now->toDateString()),
                'this_week'    => $query->whereBetween('journal_date', [$now->copy()->startOfWeek()->toDateString(), $now->copy()->endOfWeek()->toDateString()]),
                'this_month'   => $query->whereBetween('journal_date', [$now->copy()->startOfMonth()->toDateString(), $now->copy()->endOfMonth()->toDateString()]),
                'this_quarter' => $query->whereBetween('journal_date', [$now->copy()->startOfQuarter()->toDateString(), $now->copy()->endOfQuarter()->toDateString()]),
                'this_year'    => $query->whereBetween('journal_date', [$now->copy()->startOfYear()->toDateString(), $now->copy()->endOfYear()->toDateString()]),
                default        => null,
            };
        }

        if ($request->filled('date_from')) {
            $query->whereDate('journal_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('journal_date', '<=', $request->date_to);
        }

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('journal_number', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%")
                    ->orWhereHas('lines', function ($lineQuery) use ($search) {
                        $lineQuery->where('account_name', 'like', "%{$search}%")
                            ->orWhere('description', 'like', "%{$search}%")
                            ->orWhere('contact_name', 'like', "%{$search}%");
                    });
            });
        }

        $sortBy = $request->input('sort_by', 'journal_date');
        $sortDir = $request->input('sort_dir', 'desc');
        $query->orderBy($sortBy, $sortDir)->orderByDesc('id');

        $perPage = max(1, (int) $request->input('per_page', 50));
        $paginated = $query->paginate($perPage);

        $paginated->getCollection()->transform(fn (AccountsManualJournal $journal) => $this->formatJournal($journal));

        return $this->success([
            'journals' => $paginated->items(),
            'summary'  => [
                'total_journals'  => (int) ($summaryRow->total_journals ?? 0),
                'published_count' => (int) ($summaryRow->published_count ?? 0),
                'draft_count'     => (int) ($summaryRow->draft_count ?? 0),
                'total_amount'    => round((float) ($summaryRow->total_amount ?? 0), 2),
            ],
            'pagination' => [
                'current_page' => $paginated->currentPage(),
                'last_page'    => $paginated->lastPage(),
                'per_page'     => $paginated->perPage(),
                'total'        => $paginated->total(),
            ],
        ]);
    }

    /**
     * Return dropdown options, active accounts, contacts, currencies, and next journal number.
     */
    public function formOptions(): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        // Ensure default chart of accounts exist if none have been seeded yet.
        $accountsQuery = AccountsChartOfAccount::query()->where('status', 'active');
        $this->applyCompanyScope($accountsQuery, $companyId);
        $accounts = $accountsQuery
            ->orderBy('account_category')
            ->orderBy('account_type')
            ->orderBy('account_name')
            ->get(['id', 'account_name', 'account_code', 'account_type', 'account_category', 'currency']);

        // Customers and Vendors for line-level contact selection.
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

        // Latest exchange rates per currency from currency adjustments.
        $latestRates = AccountsCurrencyAdjustment::query()
            ->when($companyId, function ($query) use ($companyId) {
                $query->where(function ($q) use ($companyId) {
                    $q->where('company_id', $companyId)->orWhereNull('company_id');
                });
            })
            ->latest('adjustment_date')
            ->latest('id')
            ->get()
            ->unique('currency_code')
            ->keyBy('currency_code');

        $baseCurrency = RegionalSetting::getDefaultCurrency($companyId);

        $currencies = array_map(function ($curr) use ($latestRates, $baseCurrency) {
            $last = $latestRates->get($curr['code']);
            return [
                'code'          => $curr['code'],
                'label'         => $curr['label'],
                'exchange_rate' => $curr['code'] === $baseCurrency
                    ? 1.0
                    : (float) ($last ? $last->exchange_rate : (app(CurrencyConversionService::class)->getExchangeRate($curr['code'], $baseCurrency)['rate'] ?? $curr['default_rate'])),
            ];
        }, self::DEFAULT_CURRENCIES);

        $settings = $this->getOrCreateNumberSettings($companyId);
        $nextJournalNumber = $this->peekNextJournalNumber($settings, $companyId);

        return $this->success([
            'base_currency'     => $baseCurrency,
            'reporting_methods' => self::REPORTING_METHODS,
            'currencies'        => $currencies,
            'accounts'          => $accounts->map(fn ($a) => [
                'id'               => $a->id,
                'name'             => $a->account_name,
                'account_name'     => $a->account_name,
                'account_code'     => $a->account_code,
                'account_type'     => $a->account_type,
                'account_category' => $a->account_category,
                'currency'         => $a->currency,
            ])->values(),
            'contacts' => [
                'customers' => $customers,
                'vendors'   => $vendors,
                'all'       => $customers->concat($vendors)->values(),
            ],
            'next_journal_number' => $nextJournalNumber,
            'number_settings'     => $this->formatNumberSettings($settings),
        ]);
    }

    /**
     * Get journal numbering settings.
     */
    public function getNumberSettings(): JsonResponse
    {
        $companyId = auth('api')->user()?->company_id;
        $settings = $this->getOrCreateNumberSettings($companyId);

        return $this->success($this->formatNumberSettings($settings));
    }

    /**
     * Update journal numbering settings.
     */
    public function updateNumberSettings(Request $request): JsonResponse
    {
        $normalized = [
            'auto_generate'       => $request->input('auto_generate', $request->input('autoGenerate', true)),
            'prefix'              => $request->input('prefix', ''),
            'next_number'         => $request->input('next_number', $request->input('nextNumber', 1)),
            'padding'             => $request->input('padding', 0),
            'restart_fiscal_year' => $request->input('restart_fiscal_year', $request->input('restartFiscalYear', false)),
        ];

        $validated = validator($normalized, [
            'auto_generate'       => 'required|boolean',
            'prefix'              => 'nullable|string|max:30',
            'next_number'         => 'required|integer|min:1',
            'padding'             => 'nullable|integer|min:0|max:10',
            'restart_fiscal_year' => 'nullable|boolean',
        ])->validate();

        $user = auth('api')->user();
        $companyId = $user?->company_id;
        $settings = $this->getOrCreateNumberSettings($companyId);

        $settings->update([
            'auto_generate'       => (bool) $validated['auto_generate'],
            'prefix'              => trim((string) ($validated['prefix'] ?? '')),
            'next_number'         => (int) $validated['next_number'],
            'padding'             => (int) ($validated['padding'] ?? 0),
            'restart_fiscal_year' => (bool) ($validated['restart_fiscal_year'] ?? false),
            'updated_by'          => $user?->id,
        ]);

        return $this->success(
            $this->formatNumberSettings($settings->fresh()),
            'Journal number settings updated successfully.'
        );
    }

    /**
     * Store a newly created manual journal (as Published or Draft).
     */
    public function store(Request $request): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $payload = $this->normalizeAndValidatePayload($request, $companyId);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        if ($lockError = AccountsTransactionLock::lockMessageForDate($companyId, 'accountant', $payload['journal_date'])) {
            return $this->error($lockError, 422);
        }

        $journal = DB::transaction(function () use ($payload, $request, $user, $companyId) {
            $settings = $this->getOrCreateNumberSettings($companyId);
            $journalNumber = $payload['journal_number'];

            if ($journalNumber === '') {
                $journalNumber = $this->consumeNextJournalNumber($settings, $companyId);
            } elseif ($settings->auto_generate && $journalNumber === $this->peekNextJournalNumber($settings, $companyId)) {
                $this->advanceNumberSettings($settings, $companyId);
            }

            $status = $payload['status'];

            $journal = AccountsManualJournal::create([
                'company_id'           => $companyId,
                'journal_number'       => $journalNumber,
                'journal_date'         => $payload['journal_date'],
                'reverse_date'         => $payload['reverse_date'],
                'publish_reverse_only' => $payload['publish_reverse_only'],
                'reference_number'     => $payload['reference_number'],
                'notes'                => $payload['notes'],
                'reporting_method'     => $payload['reporting_method'],
                'currency_code'        => $payload['currency_code'],
                'currency_label'       => $payload['currency_label'],
                'exchange_rate'        => $payload['exchange_rate'],
                'sub_total'            => $payload['total_debit'],
                'total_debit'          => $payload['total_debit'],
                'total_credit'         => $payload['total_credit'],
                'total'                => $payload['total_debit'],
                'base_total'           => $payload['base_total'],
                'status'               => $status,
                'published_at'         => $status === 'published' ? now() : null,
                'created_by'           => $user?->id,
                'updated_by'           => $user?->id,
            ]);

            $this->syncJournalLines($journal, $payload['lines']);
            $journal->load('lines');

            if ($status === 'published') {
                $this->applyBalanceImpact($journal, 1);
            }

            $this->logActivity(
                $journal,
                $status === 'published' ? 'published' : 'created',
                $status === 'published'
                    ? "Journal #{$journal->journal_number} created and published for {$journal->currency_code} " . number_format((float) $journal->total, 2)
                    : "Journal #{$journal->journal_number} saved as draft.",
                $user?->id
            );

            // Handle inline uploaded attachments if sent with multipart/form-data.
            if ($request->hasFile('attachments')) {
                $this->storeUploadedAttachments($journal, $request->file('attachments'), $user?->id);
            }

            // Create linked reverse journal if reverse_date is configured and journal is published.
            if ($status === 'published' && $journal->reverse_date) {
                $this->createLinkedReverseJournal($journal, $user?->id);
            }

            return $journal->fresh(['lines', 'attachments', 'activityLogs.actor:id,username', 'reversedFrom:id,journal_number', 'reverseJournal:id,journal_number,status,journal_date']);
        });

        return $this->success(
            $this->formatJournal($journal, true),
            $journal->status === 'published'
                ? 'Manual journal published successfully.'
                : 'Manual journal saved as draft.',
            201
        );
    }

    /**
     * Display a specific manual journal with lines, attachments, and activity logs.
     */
    public function show(AccountsManualJournal $manualJournal): JsonResponse
    {
        if (!$this->ensureCompanyAccess($manualJournal)) {
            return $this->error('Manual journal not found.', 404);
        }

        $manualJournal->load([
            'lines',
            'attachments.uploader:id,username',
            'activityLogs.actor:id,username',
            'reversedFrom:id,journal_number,journal_date,status',
            'reverseJournal:id,journal_number,journal_date,status',
        ]);

        return $this->success($this->formatJournal($manualJournal, true));
    }

    /**
     * Update an existing manual journal.
     */
    public function update(Request $request, AccountsManualJournal $manualJournal): JsonResponse
    {
        if (!$this->ensureCompanyAccess($manualJournal)) {
            return $this->error('Manual journal not found.', 404);
        }

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $payload = $this->normalizeAndValidatePayload($request, $companyId, $manualJournal);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        if ($manualJournal->journal_date && ($lockError = AccountsTransactionLock::lockMessageForDate($companyId, 'accountant', $manualJournal->journal_date->toDateString()))) {
            return $this->error($lockError, 422);
        }
        if ($lockError = AccountsTransactionLock::lockMessageForDate($companyId, 'accountant', $payload['journal_date'])) {
            return $this->error($lockError, 422);
        }

        $updated = DB::transaction(function () use ($manualJournal, $payload, $user) {
            $manualJournal->load('lines');
            $wasPublished = $manualJournal->status === 'published';

            // Reverse previously posted balances before applying updated lines.
            if ($wasPublished) {
                $this->applyBalanceImpact($manualJournal, -1);
            }

            $newStatus = $payload['status'];

            $manualJournal->update([
                'journal_number'       => $payload['journal_number'] !== '' ? $payload['journal_number'] : $manualJournal->journal_number,
                'journal_date'         => $payload['journal_date'],
                'reverse_date'         => $payload['reverse_date'],
                'publish_reverse_only' => $payload['publish_reverse_only'],
                'reference_number'     => $payload['reference_number'],
                'notes'                => $payload['notes'],
                'reporting_method'     => $payload['reporting_method'],
                'currency_code'        => $payload['currency_code'],
                'currency_label'       => $payload['currency_label'],
                'exchange_rate'        => $payload['exchange_rate'],
                'sub_total'            => $payload['total_debit'],
                'total_debit'          => $payload['total_debit'],
                'total_credit'         => $payload['total_credit'],
                'total'                => $payload['total_debit'],
                'base_total'           => $payload['base_total'],
                'status'               => $newStatus,
                'published_at'         => $newStatus === 'published'
                    ? ($manualJournal->published_at ?? now())
                    : null,
                'updated_by'           => $user?->id,
            ]);

            $this->syncJournalLines($manualJournal, $payload['lines']);
            $manualJournal->load('lines');

            if ($newStatus === 'published') {
                $this->applyBalanceImpact($manualJournal, 1);

                if ($manualJournal->reverse_date && !$manualJournal->reverse_journal_id) {
                    $this->createLinkedReverseJournal($manualJournal, $user?->id);
                }
            }

            $this->logActivity(
                $manualJournal,
                'updated',
                "Journal #{$manualJournal->journal_number} updated.",
                $user?->id
            );

            return $manualJournal->fresh([
                'lines',
                'attachments.uploader:id,username',
                'activityLogs.actor:id,username',
                'reversedFrom:id,journal_number,journal_date,status',
                'reverseJournal:id,journal_number,journal_date,status',
            ]);
        });

        return $this->success(
            $this->formatJournal($updated, true),
            'Manual journal updated successfully.'
        );
    }

    /**
     * Publish a draft manual journal and post its amounts to the Chart of Accounts.
     */
    public function publish(AccountsManualJournal $manualJournal): JsonResponse
    {
        if (!$this->ensureCompanyAccess($manualJournal)) {
            return $this->error('Manual journal not found.', 404);
        }

        if ($manualJournal->status === 'published') {
            return $this->error('Journal is already published.', 422);
        }

        if ($manualJournal->journal_date && ($lockError = AccountsTransactionLock::lockMessageForDate(auth('api')->user()?->company_id, 'accountant', $manualJournal->journal_date->toDateString()))) {
            return $this->error($lockError, 422);
        }

        $manualJournal->load('lines');
        if ($manualJournal->lines->count() < 2) {
            return $this->error('A journal must have at least two lines to be published.', 422);
        }

        $totalDebit = round((float) $manualJournal->lines->sum('debit'), 2);
        $totalCredit = round((float) $manualJournal->lines->sum('credit'), 2);
        if ($totalDebit <= 0 || abs($totalDebit - $totalCredit) >= 0.005) {
            return $this->error('Total debits and credits must be equal and greater than zero before publishing.', 422);
        }

        $user = auth('api')->user();

        $published = DB::transaction(function () use ($manualJournal, $user) {
            $manualJournal->update([
                'status'       => 'published',
                'published_at' => now(),
                'updated_by'   => $user?->id,
            ]);

            $this->applyBalanceImpact($manualJournal, 1);

            $this->logActivity(
                $manualJournal,
                'published',
                "Journal #{$manualJournal->journal_number} published.",
                $user?->id
            );

            if ($manualJournal->reverse_date && !$manualJournal->reverse_journal_id) {
                $this->createLinkedReverseJournal($manualJournal, $user?->id);
            }

            return $manualJournal->fresh([
                'lines',
                'attachments.uploader:id,username',
                'activityLogs.actor:id,username',
                'reversedFrom:id,journal_number,journal_date,status',
                'reverseJournal:id,journal_number,journal_date,status',
            ]);
        });

        return $this->success(
            $this->formatJournal($published, true),
            'Manual journal published successfully.'
        );
    }

    /**
     * Revert a published journal back to draft and reverse its Chart of Accounts posting.
     */
    public function unpublish(AccountsManualJournal $manualJournal): JsonResponse
    {
        if (!$this->ensureCompanyAccess($manualJournal)) {
            return $this->error('Manual journal not found.', 404);
        }

        if ($manualJournal->status === 'draft') {
            return $this->error('Journal is already a draft.', 422);
        }

        if ($manualJournal->journal_date && ($lockError = AccountsTransactionLock::lockMessageForDate(auth('api')->user()?->company_id, 'accountant', $manualJournal->journal_date->toDateString()))) {
            return $this->error($lockError, 422);
        }

        $user = auth('api')->user();

        $draft = DB::transaction(function () use ($manualJournal, $user) {
            $manualJournal->load('lines');
            $this->applyBalanceImpact($manualJournal, -1);

            $manualJournal->update([
                'status'       => 'draft',
                'published_at' => null,
                'updated_by'   => $user?->id,
            ]);

            $this->logActivity(
                $manualJournal,
                'marked_draft',
                "Journal #{$manualJournal->journal_number} reverted to draft.",
                $user?->id
            );

            return $manualJournal->fresh([
                'lines',
                'attachments.uploader:id,username',
                'activityLogs.actor:id,username',
                'reversedFrom:id,journal_number,journal_date,status',
                'reverseJournal:id,journal_number,journal_date,status',
            ]);
        });

        return $this->success(
            $this->formatJournal($draft, true),
            'Manual journal reverted to draft.'
        );
    }

    /**
     * Duplicate an existing journal as a new draft with the next journal number.
     */
    public function duplicate(AccountsManualJournal $manualJournal): JsonResponse
    {
        if (!$this->ensureCompanyAccess($manualJournal)) {
            return $this->error('Manual journal not found.', 404);
        }

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $copy = DB::transaction(function () use ($manualJournal, $user, $companyId) {
            $manualJournal->load('lines');
            $settings = $this->getOrCreateNumberSettings($companyId);
            $nextNumber = $this->consumeNextJournalNumber($settings, $companyId);

            $copy = AccountsManualJournal::create([
                'company_id'           => $companyId ?? $manualJournal->company_id,
                'journal_number'       => $nextNumber,
                'journal_date'         => now()->toDateString(),
                'reverse_date'         => null,
                'publish_reverse_only' => false,
                'reference_number'     => $manualJournal->reference_number,
                'notes'                => $manualJournal->notes,
                'reporting_method'     => $manualJournal->reporting_method,
                'currency_code'        => $manualJournal->currency_code,
                'currency_label'       => $manualJournal->currency_label,
                'exchange_rate'        => $manualJournal->exchange_rate,
                'sub_total'            => $manualJournal->sub_total,
                'total_debit'          => $manualJournal->total_debit,
                'total_credit'         => $manualJournal->total_credit,
                'total'                => $manualJournal->total,
                'base_total'           => $manualJournal->base_total,
                'status'               => 'draft',
                'published_at'         => null,
                'created_by'           => $user?->id,
                'updated_by'           => $user?->id,
            ]);

            foreach ($manualJournal->lines as $index => $line) {
                AccountsManualJournalLine::create([
                    'journal_id'   => $copy->id,
                    'line_order'   => $index,
                    'account_id'   => $line->account_id,
                    'account_name' => $line->account_name,
                    'description'  => $line->description,
                    'contact_type' => $line->contact_type,
                    'contact_id'   => $line->contact_id,
                    'contact_name' => $line->contact_name,
                    'debit'        => $line->debit,
                    'credit'       => $line->credit,
                    'base_debit'   => $line->base_debit,
                    'base_credit'  => $line->base_credit,
                ]);
            }

            $this->logActivity(
                $copy,
                'duplicated',
                "Duplicated from journal #{$manualJournal->journal_number} as draft.",
                $user?->id
            );

            return $copy->fresh(['lines', 'attachments', 'activityLogs.actor:id,username']);
        });

        return $this->success(
            $this->formatJournal($copy, true),
            'Manual journal duplicated as draft.',
            201
        );
    }

    /**
     * Create a reversing journal entry (swapping debits and credits) for a published journal.
     */
    public function reverse(Request $request, AccountsManualJournal $manualJournal): JsonResponse
    {
        if (!$this->ensureCompanyAccess($manualJournal)) {
            return $this->error('Manual journal not found.', 404);
        }

        if ($manualJournal->status !== 'published') {
            return $this->error('Only published journals can be reversed.', 422);
        }

        if ($manualJournal->reverse_journal_id) {
            return $this->error('A reversing journal already exists for this entry.', 422);
        }

        $validated = $request->validate([
            'reverse_date' => 'nullable|date|after_or_equal:' . $manualJournal->journal_date->toDateString(),
            'status'       => 'nullable|in:draft,published,Draft,Published',
        ]);

        $user = auth('api')->user();

        $reverseJournal = DB::transaction(function () use ($manualJournal, $validated, $user) {
            $reverseDate = $validated['reverse_date'] ?? now()->toDateString();
            $requestedStatus = isset($validated['status']) ? strtolower($validated['status']) : 'published';

            $manualJournal->update([
                'reverse_date' => $reverseDate,
                'updated_by'   => $user?->id,
            ]);

            return $this->createLinkedReverseJournal($manualJournal->fresh('lines'), $user?->id, $requestedStatus);
        });

        return $this->success(
            $this->formatJournal(
                $reverseJournal->fresh(['lines', 'attachments', 'activityLogs.actor:id,username', 'reversedFrom:id,journal_number']),
                true
            ),
            'Reversing journal created successfully.',
            201
        );
    }

    /**
     * Get activity logs for a manual journal.
     */
    public function activityLogs(AccountsManualJournal $manualJournal): JsonResponse
    {
        if (!$this->ensureCompanyAccess($manualJournal)) {
            return $this->error('Manual journal not found.', 404);
        }

        $logs = $manualJournal->activityLogs()
            ->with('actor:id,username')
            ->get()
            ->map(fn (AccountsManualJournalActivityLog $log) => $this->formatActivityLog($log));

        return $this->success($logs);
    }

    /**
     * Upload one or more supporting attachments (max 5 files per journal, 10MB each).
     */
    public function uploadAttachments(Request $request, AccountsManualJournal $manualJournal): JsonResponse
    {
        if (!$this->ensureCompanyAccess($manualJournal)) {
            return $this->error('Manual journal not found.', 404);
        }

        $request->validate([
            'files'   => 'required|array|min:1|max:' . self::MAX_ATTACHMENTS_PER_JOURNAL,
            'files.*' => 'required|file|max:10240',
        ]);

        $existingCount = $manualJournal->attachments()->count();
        $incomingFiles = $request->file('files', []);

        if ($existingCount + count($incomingFiles) > self::MAX_ATTACHMENTS_PER_JOURNAL) {
            return $this->error(
                'A maximum of ' . self::MAX_ATTACHMENTS_PER_JOURNAL . ' attachments are allowed per journal.',
                422
            );
        }

        $user = auth('api')->user();
        $created = $this->storeUploadedAttachments($manualJournal, $incomingFiles, $user?->id);

        return $this->success(
            collect($created)->map(fn (AccountsManualJournalAttachment $att) => $this->formatAttachment($att))->values(),
            'Attachment(s) uploaded successfully.',
            201
        );
    }

    /**
     * Download a journal attachment.
     */
    public function downloadAttachment(AccountsManualJournal $manualJournal, AccountsManualJournalAttachment $attachment): StreamedResponse|JsonResponse
    {
        if (!$this->ensureCompanyAccess($manualJournal) || $attachment->journal_id !== $manualJournal->id) {
            return $this->error('Attachment not found.', 404);
        }

        if (!Storage::disk('local')->exists($attachment->file_path)) {
            return $this->error('Attachment file is missing on server.', 404);
        }

        return Storage::disk('local')->download($attachment->file_path, $attachment->file_name);
    }

    /**
     * Delete a journal attachment.
     */
    public function deleteAttachment(AccountsManualJournal $manualJournal, AccountsManualJournalAttachment $attachment): JsonResponse
    {
        if (!$this->ensureCompanyAccess($manualJournal) || $attachment->journal_id !== $manualJournal->id) {
            return $this->error('Attachment not found.', 404);
        }

        $fileName = $attachment->file_name;
        if (Storage::disk('local')->exists($attachment->file_path)) {
            Storage::disk('local')->delete($attachment->file_path);
        }

        $attachment->delete();

        $this->logActivity(
            $manualJournal,
            'attachment_deleted',
            "Removed attachment '{$fileName}'.",
            auth('api')->id()
        );

        return $this->success(null, 'Attachment deleted successfully.');
    }

    /**
     * Delete a manual journal and reverse its Chart of Accounts posting if published.
     */
    public function destroy(AccountsManualJournal $manualJournal): JsonResponse
    {
        if (!$this->ensureCompanyAccess($manualJournal)) {
            return $this->error('Manual journal not found.', 404);
        }

        if ($manualJournal->journal_date && ($lockError = AccountsTransactionLock::lockMessageForDate(auth('api')->user()?->company_id, 'accountant', $manualJournal->journal_date->toDateString()))) {
            return $this->error($lockError, 422);
        }

        $user = auth('api')->user();

        DB::transaction(function () use ($manualJournal, $user) {
            $manualJournal->load(['lines', 'attachments']);

            if ($manualJournal->status === 'published') {
                $this->applyBalanceImpact($manualJournal, -1);
            }

            // Clear link on original journal if this was a reverse journal.
            if ($manualJournal->reversed_from_id) {
                AccountsManualJournal::where('id', $manualJournal->reversed_from_id)
                    ->where('reverse_journal_id', $manualJournal->id)
                    ->update(['reverse_journal_id' => null]);
            }

            // Remove stored attachment files.
            foreach ($manualJournal->attachments as $attachment) {
                if (Storage::disk('local')->exists($attachment->file_path)) {
                    Storage::disk('local')->delete($attachment->file_path);
                }
            }

            $this->logActivity(
                $manualJournal,
                'deleted',
                "Journal #{$manualJournal->journal_number} deleted.",
                $user?->id
            );

            $manualJournal->delete();
        });

        return $this->success(null, 'Manual journal deleted successfully.');
    }

    /* =====================================================================
     * Internal Helpers
     * ===================================================================== */

    /**
     * Normalize camelCase / snake_case inputs and enforce double-entry validation rules.
     */
    private function normalizeAndValidatePayload(
        Request $request,
        ?int $companyId,
        ?AccountsManualJournal $existing = null
    ): array|JsonResponse {
        $baseCurrency = RegionalSetting::getDefaultCurrency($companyId);
        $rawCurrency = trim((string) $request->input('currency_code', $request->input('currency', $baseCurrency)));
        [$currencyCode, $currencyLabel] = $this->parseCurrency($rawCurrency, $baseCurrency);

        $defaultRate = $currencyCode === $baseCurrency
            ? 1.0
            : $this->resolveExchangeRate($currencyCode, $companyId);

        $exchangeRate = (float) $request->input('exchange_rate', $request->input('exchangeRate', $defaultRate));
        if ($currencyCode === $baseCurrency) {
            $exchangeRate = 1.0;
        }

        $rawStatus = $request->input('status', $existing ? $existing->status : 'published');
        $status = strtolower((string) $rawStatus);

        $normalized = [
            'journal_number'       => trim((string) $request->input('journal_number', $request->input('journalNumber', $existing?->journal_number ?? ''))),
            'journal_date'         => $request->input('journal_date', $request->input('date')),
            'reverse_date'         => $request->input('reverse_date', $request->input('reverseDate')) ?: null,
            'publish_reverse_only' => filter_var(
                $request->input('publish_reverse_only', $request->input('publishReverseOnly', false)),
                FILTER_VALIDATE_BOOLEAN
            ),
            'reference_number'     => $request->input('reference_number', $request->input('referenceNumber')) ?: null,
            'notes'                => trim((string) $request->input('notes', '')),
            'reporting_method'     => $request->input('reporting_method', $request->input('reportingMethod', 'Accrual and Cash')),
            'currency_code'        => $currencyCode,
            'currency_label'       => $currencyLabel,
            'exchange_rate'        => $exchangeRate,
            'status'               => $status,
            'lines'                => $request->input('lines', []),
        ];

        $validated = validator($normalized, [
            'journal_number'       => 'nullable|string|max:60',
            'journal_date'         => 'required|date',
            'reverse_date'         => 'nullable|date|after_or_equal:journal_date',
            'publish_reverse_only' => 'boolean',
            'reference_number'     => 'nullable|string|max:100',
            'notes'                => 'required|string|max:500',
            'reporting_method'     => ['required', Rule::in(self::REPORTING_METHODS)],
            'currency_code'        => 'required|string|max:10',
            'currency_label'       => 'required|string|max:100',
            'exchange_rate'        => 'required|numeric|gt:0',
            'status'               => 'required|in:draft,published',
            'lines'                => 'required|array|min:2',
        ])->validate();

        // Check unique journal number per company when explicitly provided.
        if ($validated['journal_number'] !== '') {
            $dupQuery = AccountsManualJournal::query()
                ->where('journal_number', $validated['journal_number']);
            $this->applyCompanyScope($dupQuery, $companyId);
            if ($existing) {
                $dupQuery->where('id', '!=', $existing->id);
            }
            if ($dupQuery->exists()) {
                return $this->error("Journal number '{$validated['journal_number']}' already exists.", 422);
            }
        }

        // Validate and normalize every journal line.
        $preparedLines = [];
        $totalDebit = 0.0;
        $totalCredit = 0.0;

        foreach ($validated['lines'] as $index => $rawLine) {
            $lineNum = $index + 1;
            $accountId = $rawLine['account_id'] ?? $rawLine['accountId'] ?? null;
            $accountNameInput = trim((string) ($rawLine['account_name'] ?? $rawLine['account'] ?? ''));

            $account = $this->resolveAccount($accountId, $accountNameInput, $companyId);
            if (!$account && $accountNameInput === '') {
                return $this->error("Line {$lineNum}: An account is required.", 422);
            }
            if ($account && $account->status !== 'active') {
                return $this->error("Line {$lineNum}: Account '{$account->account_name}' is inactive.", 422);
            }

            $debit = round(max(0, (float) ($rawLine['debit'] ?? 0)), 2);
            $credit = round(max(0, (float) ($rawLine['credit'] ?? 0)), 2);

            if ($debit > 0 && $credit > 0) {
                return $this->error("Line {$lineNum}: A journal line cannot have both debit and credit amounts.", 422);
            }

            if ($debit <= 0 && $credit <= 0) {
                return $this->error("Line {$lineNum}: Enter a debit or credit amount greater than zero.", 422);
            }

            $baseDebit = round($debit * $validated['exchange_rate'], 2);
            $baseCredit = round($credit * $validated['exchange_rate'], 2);

            $totalDebit += $debit;
            $totalCredit += $credit;

            $preparedLines[] = [
                'line_order'   => $index,
                'account_id'   => $account?->id,
                'account_name' => $account ? $account->account_name : $accountNameInput,
                'description'  => isset($rawLine['description']) && trim((string) $rawLine['description']) !== ''
                    ? trim((string) $rawLine['description'])
                    : null,
                'contact_type' => $rawLine['contact_type'] ?? $rawLine['contactType'] ?? null,
                'contact_id'   => $rawLine['contact_id'] ?? $rawLine['contactId'] ?? null,
                'contact_name' => isset($rawLine['contact_name']) || isset($rawLine['contact'])
                    ? (trim((string) ($rawLine['contact_name'] ?? $rawLine['contact'] ?? '')) ?: null)
                    : null,
                'debit'        => $debit,
                'credit'       => $credit,
                'base_debit'   => $baseDebit,
                'base_credit'  => $baseCredit,
            ];
        }

        $totalDebit = round($totalDebit, 2);
        $totalCredit = round($totalCredit, 2);

        if ($totalDebit <= 0 || abs($totalDebit - $totalCredit) >= 0.005) {
            $diff = number_format(abs($totalDebit - $totalCredit), 2);
            return $this->error(
                "Journal entry is not balanced. Total debits and credits must be equal (difference: {$diff}).",
                422
            );
        }

        $validated['lines'] = $preparedLines;
        $validated['total_debit'] = $totalDebit;
        $validated['total_credit'] = $totalCredit;
        $validated['base_total'] = round($totalDebit * $validated['exchange_rate'], 2);

        return $validated;
    }

    /**
     * Resolve an account by ID or exact name within company scope.
     */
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

    /**
     * Replace all lines for a journal.
     */
    private function syncJournalLines(AccountsManualJournal $journal, array $lines): void
    {
        $journal->lines()->delete();

        foreach ($lines as $line) {
            AccountsManualJournalLine::create(array_merge($line, [
                'journal_id' => $journal->id,
            ]));
        }
    }

    /**
     * Apply (+1) or reverse (-1) the balance effect of a journal on Chart of Accounts.
     *
     * Normal debit accounts (asset, expense):   balance += (debit - credit)
     * Normal credit accounts (liability, equity, income): balance += (credit - debit)
     */
    private function applyBalanceImpact(AccountsManualJournal $journal, int $direction = 1): void
    {
        $journal->loadMissing('lines');

        foreach ($journal->lines as $line) {
            if (!$line->account_id) {
                continue;
            }

            $account = AccountsChartOfAccount::where('id', $line->account_id)
                ->lockForUpdate()
                ->first();

            if (!$account) {
                continue;
            }

            $debit = (float) $line->base_debit;
            $credit = (float) $line->base_credit;

            $isDebitNormal = in_array($account->account_category, ['asset', 'expense'], true);
            $delta = $isDebitNormal ? ($debit - $credit) : ($credit - $debit);

            $account->balance = round((float) $account->balance + ($delta * $direction), 2);
            $account->save();
        }
    }

    /**
     * Create a linked reversing journal entry (swapping debit and credit on every line).
     */
    private function createLinkedReverseJournal(
        AccountsManualJournal $original,
        ?int $userId,
        ?string $forcedStatus = null
    ): AccountsManualJournal {
        $original->loadMissing('lines');
        $companyId = $original->company_id;
        $settings = $this->getOrCreateNumberSettings($companyId);
        $reverseNumber = $this->consumeNextJournalNumber($settings, $companyId);

        $reverseDate = $original->reverse_date
            ? Carbon::parse($original->reverse_date)->toDateString()
            : now()->toDateString();

        if ($forcedStatus !== null) {
            $reverseStatus = $forcedStatus;
        } elseif ($original->publish_reverse_only && $reverseDate > now()->toDateString()) {
            $reverseStatus = 'draft';
        } else {
            $reverseStatus = 'published';
        }

        $reverse = AccountsManualJournal::create([
            'company_id'           => $companyId,
            'journal_number'       => $reverseNumber,
            'journal_date'         => $reverseDate,
            'reverse_date'         => null,
            'publish_reverse_only' => false,
            'reversed_from_id'     => $original->id,
            'reference_number'     => $original->reference_number,
            'notes'                => mb_substr("Reversing journal for #{$original->journal_number}: {$original->notes}", 0, 500),
            'reporting_method'     => $original->reporting_method,
            'currency_code'        => $original->currency_code,
            'currency_label'       => $original->currency_label,
            'exchange_rate'        => $original->exchange_rate,
            'sub_total'            => $original->sub_total,
            'total_debit'          => $original->total_credit,
            'total_credit'         => $original->total_debit,
            'total'                => $original->total,
            'base_total'           => $original->base_total,
            'status'               => $reverseStatus,
            'published_at'         => $reverseStatus === 'published' ? now() : null,
            'created_by'           => $userId,
            'updated_by'           => $userId,
        ]);

        foreach ($original->lines as $index => $line) {
            AccountsManualJournalLine::create([
                'journal_id'   => $reverse->id,
                'line_order'   => $index,
                'account_id'   => $line->account_id,
                'account_name' => $line->account_name,
                'description'  => $line->description,
                'contact_type' => $line->contact_type,
                'contact_id'   => $line->contact_id,
                'contact_name' => $line->contact_name,
                'debit'        => $line->credit,
                'credit'       => $line->debit,
                'base_debit'   => $line->base_credit,
                'base_credit'  => $line->base_debit,
            ]);
        }

        $reverse->load('lines');

        if ($reverseStatus === 'published') {
            $this->applyBalanceImpact($reverse, 1);
        }

        $original->update(['reverse_journal_id' => $reverse->id]);

        $this->logActivity(
            $reverse,
            'reversed',
            $reverseStatus === 'published'
                ? "Auto-generated reversing journal for #{$original->journal_number} and published."
                : "Scheduled reversing journal for #{$original->journal_number} (will publish on {$reverseDate}).",
            $userId
        );

        $this->logActivity(
            $original,
            'reversed',
            "Linked reversing journal #{$reverse->journal_number} created for {$reverseDate}.",
            $userId
        );

        return $reverse;
    }

    /**
     * Automatically publish scheduled draft reverse journals whose date has arrived.
     */
    private function publishDueReverseJournals(?int $companyId): void
    {
        $dueQuery = AccountsManualJournal::query()
            ->where('status', 'draft')
            ->whereNotNull('reversed_from_id')
            ->whereDate('journal_date', '<=', now()->toDateString());

        $this->applyCompanyScope($dueQuery, $companyId);
        $dueJournals = $dueQuery->with('lines')->get();

        foreach ($dueJournals as $journal) {
            DB::transaction(function () use ($journal) {
                $locked = AccountsManualJournal::where('id', $journal->id)
                    ->where('status', 'draft')
                    ->lockForUpdate()
                    ->first();

                if (!$locked) {
                    return;
                }

                $locked->update([
                    'status'       => 'published',
                    'published_at' => now(),
                ]);

                $this->applyBalanceImpact($locked, 1);

                $this->logActivity(
                    $locked,
                    'published',
                    "Scheduled reversing journal #{$locked->journal_number} automatically published on {$locked->journal_date->toDateString()}.",
                    null
                );
            });
        }
    }

    /**
     * Store uploaded attachment files on disk and in DB.
     */
    private function storeUploadedAttachments(AccountsManualJournal $journal, array $files, ?int $userId): array
    {
        $created = [];
        foreach ($files as $file) {
            $path = $file->store("accounts/manual-journals/{$journal->id}", 'local');
            $attachment = AccountsManualJournalAttachment::create([
                'journal_id'  => $journal->id,
                'file_name'   => $file->getClientOriginalName(),
                'file_path'   => $path,
                'mime_type'   => $file->getClientMimeType(),
                'file_size'   => (int) $file->getSize(),
                'uploaded_by' => $userId,
            ]);

            $this->logActivity(
                $journal,
                'attachment_added',
                "Uploaded attachment '{$attachment->file_name}'.",
                $userId
            );

            $created[] = $attachment;
        }

        return $created;
    }

    /**
     * Record a journal activity log entry.
     */
    private function logActivity(AccountsManualJournal $journal, string $action, string $description, ?int $userId): void
    {
        AccountsManualJournalActivityLog::create([
            'journal_id'   => $journal->id,
            'action'       => $action,
            'description'  => $description,
            'performed_by' => $userId,
            'created_at'   => now(),
        ]);
    }

    /**
     * Get or initialize journal numbering preferences for the company.
     */
    private function getOrCreateNumberSettings(?int $companyId): AccountsManualJournalSetting
    {
        $existing = AccountsManualJournalSetting::query()
            ->where('company_id', $companyId)
            ->first();

        if ($existing) {
            return $existing;
        }

        return AccountsManualJournalSetting::create([
            'company_id'          => $companyId,
            'auto_generate'       => true,
            'prefix'              => '',
            'next_number'         => 1,
            'padding'             => 0,
            'restart_fiscal_year' => false,
        ]);
    }

    /**
     * Preview the next available journal number without incrementing settings.
     */
    private function peekNextJournalNumber(AccountsManualJournalSetting $settings, ?int $companyId): string
    {
        $number = max(1, (int) $settings->next_number);
        $prefix = (string) ($settings->prefix ?? '');
        $padding = (int) ($settings->padding ?? 0);

        $candidate = $this->formatJournalNumber($prefix, $number, $padding);

        $guard = 0;
        while ($this->journalNumberExists($candidate, $companyId) && $guard < 500) {
            $number++;
            $candidate = $this->formatJournalNumber($prefix, $number, $padding);
            $guard++;
        }

        return $candidate;
    }

    /**
     * Reserve and return the next journal number, advancing the counter.
     */
    private function consumeNextJournalNumber(AccountsManualJournalSetting $settings, ?int $companyId): string
    {
        $number = max(1, (int) $settings->next_number);
        $prefix = (string) ($settings->prefix ?? '');
        $padding = (int) ($settings->padding ?? 0);

        $candidate = $this->formatJournalNumber($prefix, $number, $padding);

        $guard = 0;
        while ($this->journalNumberExists($candidate, $companyId) && $guard < 500) {
            $number++;
            $candidate = $this->formatJournalNumber($prefix, $number, $padding);
            $guard++;
        }

        $settings->update(['next_number' => $number + 1]);

        return $candidate;
    }

    /**
     * Advance the auto-number counter after an auto-generated number is used.
     */
    private function advanceNumberSettings(AccountsManualJournalSetting $settings, ?int $companyId): void
    {
        $next = max(1, (int) $settings->next_number) + 1;
        $prefix = (string) ($settings->prefix ?? '');
        $padding = (int) ($settings->padding ?? 0);

        $guard = 0;
        while ($this->journalNumberExists($this->formatJournalNumber($prefix, $next, $padding), $companyId) && $guard < 500) {
            $next++;
            $guard++;
        }

        $settings->update(['next_number' => $next]);
    }

    private function formatJournalNumber(string $prefix, int $number, int $padding): string
    {
        $numPart = $padding > 0 ? str_pad((string) $number, $padding, '0', STR_PAD_LEFT) : (string) $number;
        return $prefix . $numPart;
    }

    private function journalNumberExists(string $journalNumber, ?int $companyId): bool
    {
        $query = AccountsManualJournal::withTrashed()->where('journal_number', $journalNumber);
        $this->applyCompanyScope($query, $companyId);
        return $query->exists();
    }

    /**
     * Parse currency input like "INR- Indian Rupee" or "USD".
     */
    private function parseCurrency(string $raw, ?string $baseCurrency = null): array
    {
        $defaultCurr = $baseCurrency ?: RegionalSetting::getDefaultCurrency();
        $code = strtoupper(trim(explode('-', $raw)[0] ?? $defaultCurr));
        if ($code === '') {
            $code = $defaultCurr;
        }

        foreach (self::DEFAULT_CURRENCIES as $curr) {
            if ($curr['code'] === $code) {
                return [$curr['code'], $curr['label']];
            }
        }

        return [$code, str_contains($raw, '-') ? $raw : $code];
    }

    /**
     * Resolve latest exchange rate for a foreign currency.
     */
    private function resolveExchangeRate(string $currencyCode, ?int $companyId): float
    {
        $baseCurrency = RegionalSetting::getDefaultCurrency($companyId);
        if ($currencyCode === $baseCurrency) {
            return 1.0;
        }

        $latest = AccountsCurrencyAdjustment::query()
            ->where('currency_code', $currencyCode)
            ->when($companyId, function ($query) use ($companyId) {
                $query->where(function ($q) use ($companyId) {
                    $q->where('company_id', $companyId)->orWhereNull('company_id');
                });
            })
            ->latest('adjustment_date')
            ->latest('id')
            ->first();

        if ($latest) {
            return (float) $latest->exchange_rate;
        }

        return (float) (app(CurrencyConversionService::class)->getExchangeRate($currencyCode, $baseCurrency)['rate'] ?? 1.0);
    }

    private function applyCompanyScope($query, ?int $companyId): void
    {
        if ($companyId) {
            $query->where(function ($q) use ($companyId) {
                $q->where('company_id', $companyId)->orWhereNull('company_id');
            });
        }
    }

    private function ensureCompanyAccess(AccountsManualJournal $journal): bool
    {
        $companyId = auth('api')->user()?->company_id;
        if (!$companyId || !$journal->company_id) {
            return true;
        }

        return (int) $journal->company_id === (int) $companyId;
    }

    private function formatNumberSettings(AccountsManualJournalSetting $settings): array
    {
        return [
            'auto_generate'       => (bool) $settings->auto_generate,
            'autoGenerate'        => (bool) $settings->auto_generate,
            'prefix'              => (string) ($settings->prefix ?? ''),
            'next_number'         => (int) $settings->next_number,
            'nextNumber'          => (string) $settings->next_number,
            'padding'             => (int) $settings->padding,
            'restart_fiscal_year' => (bool) $settings->restart_fiscal_year,
            'restartFiscalYear'   => (bool) $settings->restart_fiscal_year,
        ];
    }

    private function formatAttachment(AccountsManualJournalAttachment $attachment): array
    {
        return [
            'id'          => $attachment->id,
            'file_name'   => $attachment->file_name,
            'fileName'    => $attachment->file_name,
            'mime_type'   => $attachment->mime_type,
            'file_size'   => (int) $attachment->file_size,
            'uploaded_by' => $attachment->relationLoaded('uploader') ? $attachment->uploader?->username : null,
            'created_at'  => $attachment->created_at?->toISOString(),
        ];
    }

    private function formatActivityLog(AccountsManualJournalActivityLog $log): array
    {
        return [
            'id'           => $log->id,
            'action'       => $log->action,
            'description'  => $log->description,
            'performed_by' => $log->relationLoaded('actor') ? ($log->actor?->username ?? 'System') : 'System',
            'created_at'   => $log->created_at?->toISOString(),
        ];
    }

    /**
     * Format a manual journal model for API responses.
     */
    private function formatJournal(AccountsManualJournal $journal, bool $includeActivityLogs = false): array
    {
        $statusLabel = $journal->status === 'published' ? 'Published' : 'Draft';

        $data = [
            'id'                  => $journal->id,
            'journalNumber'       => $journal->journal_number,
            'journal_number'      => $journal->journal_number,
            'date'                => $journal->journal_date?->toDateString(),
            'journal_date'        => $journal->journal_date?->toDateString(),
            'reverseDate'         => $journal->reverse_date?->toDateString() ?? '',
            'reverse_date'        => $journal->reverse_date?->toDateString(),
            'publishReverseOnly'  => (bool) $journal->publish_reverse_only,
            'publish_reverse_only' => (bool) $journal->publish_reverse_only,
            'reversed_from_id'    => $journal->reversed_from_id,
            'reverse_journal_id'  => $journal->reverse_journal_id,
            'reversed_from'       => $journal->relationLoaded('reversedFrom') && $journal->reversedFrom ? [
                'id'             => $journal->reversedFrom->id,
                'journal_number' => $journal->reversedFrom->journal_number,
            ] : null,
            'reverse_journal'     => $journal->relationLoaded('reverseJournal') && $journal->reverseJournal ? [
                'id'             => $journal->reverseJournal->id,
                'journal_number' => $journal->reverseJournal->journal_number,
                'journal_date'   => $journal->reverseJournal->journal_date?->toDateString(),
                'status'         => $journal->reverseJournal->status === 'published' ? 'Published' : 'Draft',
            ] : null,
            'referenceNumber'     => $journal->reference_number ?? '',
            'reference_number'    => $journal->reference_number,
            'notes'               => $journal->notes,
            'reportingMethod'     => $journal->reporting_method,
            'reporting_method'    => $journal->reporting_method,
            'currency'            => $journal->currency_label,
            'currencyCode'        => $journal->currency_code,
            'currency_code'       => $journal->currency_code,
            'exchangeRate'        => (float) $journal->exchange_rate,
            'exchange_rate'       => (float) $journal->exchange_rate,
            'subTotal'            => (float) $journal->sub_total,
            'totalDebit'          => (float) $journal->total_debit,
            'totalCredit'         => (float) $journal->total_credit,
            'total'               => (float) $journal->total,
            'baseTotal'           => (float) $journal->base_total,
            'base_total'          => (float) $journal->base_total,
            'status'              => $statusLabel,
            'status_key'          => $journal->status,
            'published_at'        => $journal->published_at?->toISOString(),
            'created_at'          => $journal->created_at?->toISOString(),
            'updated_at'          => $journal->updated_at?->toISOString(),
            'lines'               => $journal->relationLoaded('lines')
                ? $journal->lines->map(fn (AccountsManualJournalLine $line) => [
                    'id'           => $line->id,
                    'account_id'   => $line->account_id,
                    'account'      => $line->account_name,
                    'account_name' => $line->account_name,
                    'description'  => $line->description ?? '',
                    'contact_type' => $line->contact_type,
                    'contact_id'   => $line->contact_id,
                    'contact'      => $line->contact_name ?? '',
                    'contact_name' => $line->contact_name,
                    'debit'        => (float) $line->debit,
                    'credit'       => (float) $line->credit,
                    'base_debit'   => (float) $line->base_debit,
                    'base_credit'  => (float) $line->base_credit,
                ])->values()
                : [],
            'attachments'         => $journal->relationLoaded('attachments')
                ? $journal->attachments->map(fn (AccountsManualJournalAttachment $att) => $this->formatAttachment($att))->values()
                : [],
        ];

        if ($includeActivityLogs && $journal->relationLoaded('activityLogs')) {
            $data['activityLogs'] = $journal->activityLogs
                ->map(fn (AccountsManualJournalActivityLog $log) => $this->formatActivityLog($log))
                ->values();
            $data['activity_logs'] = $data['activityLogs'];
        }

        return $data;
    }
}
