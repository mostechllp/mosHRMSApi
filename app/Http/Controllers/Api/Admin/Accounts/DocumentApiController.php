<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsBankAccount;
use App\Models\AccountsBill;
use App\Models\AccountsBillItem;
use App\Models\AccountsDocument;
use App\Models\AccountsDocumentAssociation;
use App\Models\AccountsDocumentFolder;
use App\Models\AccountsExpense;
use App\Models\AccountsExpenseItem;
use App\Models\AccountsVendor;
use App\Models\User;
use App\Services\Accounts\BankStatementImportService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentApiController extends ApiController
{
    private const VALID_INBOX_TYPES = [
        'files',
        'bank_statements',
        'folder',
    ];

    private const VALID_FILE_CATEGORIES = [
        'all',
        'image',
        'pdf',
        'document',
        'spreadsheet',
        'other',
    ];

    public function __construct(
        private readonly BankStatementImportService $bankStatementImportService
    ) {
    }

    /**
     * Sidebar summary counts, visible folders, and available file type filters.
     */
    public function summary(): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $baseQuery = $this->visibleDocumentsQuery($user, $companyId);

        $allCount = (clone $baseQuery)->count();
        $filesInboxCount = (clone $baseQuery)->where('inbox_type', 'files')->whereNull('folder_id')->count();
        $bankStatementsCount = (clone $baseQuery)->where('inbox_type', 'bank_statements')->whereNull('folder_id')->count();

        $folders = AccountsDocumentFolder::query()
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
            ->visibleTo($user)
            ->withCount('documents')
            ->orderBy('name')
            ->get(['id', 'name', 'permission_type']);

        return $this->success([
            'all_count' => $allCount,
            'files_inbox_count' => $filesInboxCount,
            'bank_statements_count' => $bankStatementsCount,
            'folders' => $folders,
            'file_types' => self::VALID_FILE_CATEGORIES,
        ], 'Documents summary retrieved successfully');
    }

    /**
     * List documents for All documents, Files inbox, Bank statements inbox, or a Folder.
     */
    public function index(Request $request): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $view = strtolower((string) $request->query('view', 'all'));
        $folderId = $request->query('folder_id', $request->query('folderId'));
        $fileType = strtolower((string) $request->query('file_type', $request->query('fileType', 'all')));
        $search = trim((string) $request->query('search', ''));
        $perPage = min(max((int) $request->query('per_page', 20), 1), 100);

        $query = $this->visibleDocumentsQuery($user, $companyId)
            ->with([
                'uploader:id,username,email',
                'folder:id,name,permission_type',
                'bankAccount:id,account_name,bank_name,currency',
                'associations',
            ]);

        if ($view === 'files') {
            $query->where('inbox_type', 'files')->whereNull('folder_id');
        } elseif ($view === 'bank_statements') {
            $query->where('inbox_type', 'bank_statements')->whereNull('folder_id');
        } elseif ($view === 'folder' && $folderId) {
            $query->where('folder_id', (int) $folderId);
        } elseif ($folderId) {
            $query->where('folder_id', (int) $folderId);
        }

        if ($fileType !== '' && $fileType !== 'all' && in_array($fileType, self::VALID_FILE_CATEGORIES, true)) {
            $query->where('file_category', $fileType);
        }

        if ($search !== '') {
            $escapedSearch = addcslashes($search, '%_\\');
            $query->where('file_name', 'like', '%' . $escapedSearch . '%');
        }

        if ($request->boolean('associated_only')) {
            $query->has('associations');
        } elseif ($request->boolean('unassociated_only')) {
            $query->doesntHave('associations');
        }

        $documents = $query->latest('id')->paginate($perPage);

        return $this->success($documents, 'Documents retrieved successfully');
    }

    /**
     * Upload one or multiple documents to Files inbox, Bank statements inbox, or a Folder.
     */
    public function upload(Request $request): JsonResponse
    {
        $this->normalizeRequestInputs($request);

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        if (!$request->hasFile('files') && $request->hasFile('file')) {
            $request->files->set('files', [$request->file('file')]);
        }

        $validated = $request->validate([
            'files' => 'required|array|min:1|max:20',
            'files.*' => 'file|max:20480|mimes:jpg,jpeg,png,gif,webp,bmp,pdf,doc,docx,txt,rtf,odt,xls,xlsx,csv,ods',
            'inbox_type' => ['nullable', Rule::in(self::VALID_INBOX_TYPES)],
            'folder_id' => 'nullable|integer|exists:accounts_document_folders,id',
            'bank_account_id' => 'nullable|integer|exists:accounts_bank_accounts,id',
            'source' => ['nullable', Rule::in(['upload', 'mobile'])],
        ]);

        $folderId = $validated['folder_id'] ?? null;
        $inboxType = $validated['inbox_type'] ?? ($folderId ? 'folder' : 'files');

        if ($folderId) {
            $folder = $this->findAccessibleFolder((int) $folderId, $user, $companyId);
            if (!$folder) {
                return $this->error('Target folder not found or access denied', 404);
            }
            $inboxType = 'folder';
        }

        $bankAccountId = $validated['bank_account_id'] ?? null;
        if ($bankAccountId) {
            $bankAccount = AccountsBankAccount::query()
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
                ->find($bankAccountId);
            if (!$bankAccount) {
                return $this->error('Bank account not found', 404);
            }
        }

        $storageDir = 'accounts/documents/' . ($companyId ?? 'default');
        $created = DB::transaction(function () use ($request, $validated, $user, $companyId, $inboxType, $folderId, $bankAccountId, $storageDir) {
            $docs = [];
            foreach ($request->file('files', []) as $uploadedFile) {
                $path = $uploadedFile->store($storageDir, 'public');
                $extension = strtolower((string) $uploadedFile->getClientOriginalExtension());
                $mimeType = $uploadedFile->getMimeType();

                $doc = AccountsDocument::create([
                    'company_id' => $companyId,
                    'inbox_type' => $inboxType,
                    'folder_id' => $folderId,
                    'file_name' => $uploadedFile->getClientOriginalName(),
                    'file_path' => $path,
                    'file_extension' => $extension ?: null,
                    'file_category' => AccountsDocument::resolveFileCategory($extension, $mimeType),
                    'mime_type' => $mimeType,
                    'file_size' => (int) $uploadedFile->getSize(),
                    'source' => $validated['source'] ?? 'upload',
                    'bank_account_id' => $bankAccountId,
                    'uploaded_by' => $user?->id,
                    'created_by' => $user?->id,
                    'updated_by' => $user?->id,
                ]);

                $docs[] = $doc->load([
                    'uploader:id,username,email',
                    'folder:id,name',
                    'bankAccount:id,account_name,bank_name',
                ]);
            }

            return $docs;
        });

        return $this->success($created, 'Document(s) uploaded successfully', 201);
    }

    /**
     * Show a single document with folder, associations, and imported bank transactions.
     */
    public function show(int $id): JsonResponse
    {
        $user = auth('api')->user();
        $document = $this->findAccessibleDocument($id, $user, $user?->company_id);

        if (!$document) {
            return $this->error('Document not found', 404);
        }

        $document->load([
            'uploader:id,username,email',
            'folder:id,name,permission_type',
            'bankAccount:id,account_name,bank_name,currency',
            'associations.associable',
            'bankTransactions',
        ]);

        return $this->success($document, 'Document retrieved successfully');
    }

    /**
     * Download a document file with its original filename.
     */
    public function download(int $id): StreamedResponse|JsonResponse
    {
        $user = auth('api')->user();
        $document = $this->findAccessibleDocument($id, $user, $user?->company_id);

        if (!$document) {
            return $this->error('Document not found', 404);
        }

        if (!Storage::disk('public')->exists($document->file_path)) {
            return $this->error('Stored file not found', 404);
        }

        return Storage::disk('public')->download($document->file_path, $document->file_name);
    }

    /**
     * Rename a document, move it between inboxes/folders, or update bank account.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $this->normalizeRequestInputs($request);

        $user = auth('api')->user();
        $companyId = $user?->company_id;
        $document = $this->findAccessibleDocument($id, $user, $companyId);

        if (!$document) {
            return $this->error('Document not found', 404);
        }

        $bankAccountRule = Rule::exists('accounts_bank_accounts', 'id');
        if ($companyId) {
            $bankAccountRule = $bankAccountRule->where(fn ($q) => $q->where('company_id', $companyId));
        }

        $validated = $request->validate([
            'file_name' => 'sometimes|required|string|max:255',
            'inbox_type' => ['sometimes', Rule::in(self::VALID_INBOX_TYPES)],
            'folder_id' => 'nullable|integer|exists:accounts_document_folders,id',
            'bank_account_id' => ['nullable', 'integer', $bankAccountRule],
        ]);

        $folderId = array_key_exists('folder_id', $validated) ? $validated['folder_id'] : $document->folder_id;
        $inboxType = $validated['inbox_type'] ?? $document->inbox_type;

        if (array_key_exists('folder_id', $validated)) {
            if ($folderId) {
                $folder = $this->findAccessibleFolder((int) $folderId, $user, $companyId);
                if (!$folder) {
                    return $this->error('Target folder not found or access denied', 404);
                }
                $inboxType = 'folder';
            } elseif (!isset($validated['inbox_type'])) {
                $inboxType = 'files';
            }
        } elseif (isset($validated['inbox_type']) && $validated['inbox_type'] !== 'folder') {
            $folderId = null;
        }

        $document->update([
            'file_name' => isset($validated['file_name']) ? trim($validated['file_name']) : $document->file_name,
            'inbox_type' => $inboxType,
            'folder_id' => $folderId,
            'bank_account_id' => array_key_exists('bank_account_id', $validated) ? $validated['bank_account_id'] : $document->bank_account_id,
            'updated_by' => $user?->id,
        ]);

        return $this->success(
            $document->fresh(['uploader:id,username,email', 'folder:id,name', 'bankAccount:id,account_name,bank_name']),
            'Document updated successfully'
        );
    }

    /**
     * Soft-delete a document.
     */
    public function destroy(int $id): JsonResponse
    {
        $user = auth('api')->user();
        $document = $this->findAccessibleDocument($id, $user, $user?->company_id);

        if (!$document) {
            return $this->error('Document not found', 404);
        }

        $document->update(['updated_by' => $user?->id]);
        $document->delete();

        return $this->success(null, 'Document deleted successfully');
    }

    /**
     * Move multiple documents into a folder or inbox.
     */
    public function bulkMove(Request $request): JsonResponse
    {
        $this->normalizeRequestInputs($request);

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $validated = $request->validate([
            'document_ids' => 'required|array|min:1',
            'document_ids.*' => 'integer',
            'inbox_type' => ['nullable', Rule::in(self::VALID_INBOX_TYPES)],
            'folder_id' => 'nullable|integer|exists:accounts_document_folders,id',
        ]);

        $folderId = $validated['folder_id'] ?? null;
        $inboxType = $validated['inbox_type'] ?? ($folderId ? 'folder' : 'files');

        if ($folderId) {
            $folder = $this->findAccessibleFolder((int) $folderId, $user, $companyId);
            if (!$folder) {
                return $this->error('Target folder not found or access denied', 404);
            }
            $inboxType = 'folder';
        }

        $accessibleIds = $this->visibleDocumentsQuery($user, $companyId)
            ->whereIn('id', $validated['document_ids'])
            ->pluck('id');

        $updated = $accessibleIds->isEmpty()
            ? 0
            : AccountsDocument::whereIn('id', $accessibleIds)->update([
                'inbox_type' => $inboxType,
                'folder_id' => $folderId,
                'updated_by' => $user?->id,
            ]);

        return $this->success(['moved_count' => $updated], 'Documents moved successfully');
    }

    /**
     * Soft-delete multiple documents.
     */
    public function bulkDelete(Request $request): JsonResponse
    {
        $this->normalizeRequestInputs($request);

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $validated = $request->validate([
            'document_ids' => 'required|array|min:1',
            'document_ids.*' => 'integer',
        ]);

        $docs = $this->visibleDocumentsQuery($user, $companyId)
            ->whereIn('id', $validated['document_ids'])
            ->get();

        DB::transaction(function () use ($docs, $user) {
            foreach ($docs as $doc) {
                $doc->update(['updated_by' => $user?->id]);
                $doc->delete();
            }
        });

        return $this->success(['deleted_count' => $docs->count()], 'Documents deleted successfully');
    }

    /**
     * Associate a document with an existing Accounts transaction.
     */
    public function associate(Request $request, int $id): JsonResponse
    {
        $this->normalizeRequestInputs($request);

        $user = auth('api')->user();
        $companyId = $user?->company_id;
        $document = $this->findAccessibleDocument($id, $user, $companyId);

        if (!$document) {
            return $this->error('Document not found', 404);
        }

        $validated = $request->validate([
            'entity_type' => ['required', 'string', Rule::in(array_keys(AccountsDocumentAssociation::ENTITY_MAP))],
            'entity_id' => 'required|integer|min:1',
        ]);

        $modelClass = AccountsDocumentAssociation::resolveModelClass($validated['entity_type']);
        $entity = $modelClass::query()
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->find($validated['entity_id']);

        if (!$entity) {
            return $this->error('Target transaction not found', 404);
        }

        $association = AccountsDocumentAssociation::firstOrCreate(
            [
                'document_id' => $document->id,
                'associable_type' => $modelClass,
                'associable_id' => $entity->id,
            ],
            [
                'created_by' => $user?->id,
            ]
        );

        return $this->success($association->load('associable'), 'Document associated successfully', 201);
    }

    /**
     * Remove an association between a document and a transaction.
     */
    public function unassociate(Request $request, int $id): JsonResponse
    {
        $this->normalizeRequestInputs($request);

        $user = auth('api')->user();
        $document = $this->findAccessibleDocument($id, $user, $user?->company_id);

        if (!$document) {
            return $this->error('Document not found', 404);
        }

        $validated = $request->validate([
            'entity_type' => ['required', 'string', Rule::in(array_keys(AccountsDocumentAssociation::ENTITY_MAP))],
            'entity_id' => 'required|integer|min:1',
        ]);

        $modelClass = AccountsDocumentAssociation::resolveModelClass($validated['entity_type']);

        AccountsDocumentAssociation::where('document_id', $document->id)
            ->where('associable_type', $modelClass)
            ->where('associable_id', $validated['entity_id'])
            ->delete();

        return $this->success(null, 'Document association removed successfully');
    }

    /**
     * Convert a document into an Expense or Bill and auto-associate it.
     */
    public function convert(Request $request, int $id): JsonResponse
    {
        $this->normalizeRequestInputs($request);

        $user = auth('api')->user();
        $companyId = $user?->company_id;
        $document = $this->findAccessibleDocument($id, $user, $companyId);

        if (!$document) {
            return $this->error('Document not found', 404);
        }

        $targetType = strtolower((string) $request->input('target_type', ''));
        if (!in_array($targetType, ['expense', 'bill'], true)) {
            return $this->error('target_type must be expense or bill', 422);
        }

        if ($targetType === 'expense') {
            return $this->convertToExpense($request, $document, $user, $companyId);
        }

        return $this->convertToBill($request, $document, $user, $companyId);
    }

    /**
     * Link a bank statement document to a bank account and import statement rows.
     */
    public function addToBank(Request $request, int $id): JsonResponse
    {
        $this->normalizeRequestInputs($request);

        $user = auth('api')->user();
        $companyId = $user?->company_id;
        $document = $this->findAccessibleDocument($id, $user, $companyId);

        if (!$document) {
            return $this->error('Document not found', 404);
        }

        $validated = $request->validate([
            'bank_account_id' => 'required|integer|exists:accounts_bank_accounts,id',
            'transactions' => 'nullable|array',
            'transactions.*.transaction_date' => 'nullable|date',
            'transactions.*.date' => 'nullable|date',
            'transactions.*.description' => 'nullable|string|max:500',
            'transactions.*.reference_number' => 'nullable|string|max:100',
            'transactions.*.transaction_type' => ['nullable', Rule::in(['debit', 'credit'])],
            'transactions.*.amount' => 'nullable|numeric',
            'transactions.*.debit' => 'nullable|numeric',
            'transactions.*.credit' => 'nullable|numeric',
            'transactions.*.running_balance' => 'nullable|numeric',
        ]);

        $bankAccount = AccountsBankAccount::query()
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
            ->find($validated['bank_account_id']);

        if (!$bankAccount) {
            return $this->error('Bank account not found', 404);
        }

        $result = $this->bankStatementImportService->importToBank(
            $document,
            $bankAccount,
            $validated['transactions'] ?? [],
            $user?->id
        );

        return $this->success($result, 'Bank statement added to bank successfully');
    }

    private function convertToExpense(Request $request, AccountsDocument $document, ?User $user, ?int $companyId): JsonResponse
    {
        $validated = $request->validate([
            'expense_date' => 'required|date',
            'expense_account' => 'required|string|max:150',
            'paid_through' => 'nullable|string|max:150',
            'amount' => 'required|numeric|min:0',
            'currency' => 'nullable|string|max:20',
            'vendor_id' => 'nullable|exists:accounts_vendors,id',
            'vendor_name' => 'nullable|string|max:255',
            'invoice_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:500',
            'items' => 'nullable|array',
            'items.*.expense_account' => 'required_with:items|string|max:150',
            'items.*.description' => 'nullable|string',
            'items.*.amount' => 'required_with:items|numeric|min:0',
        ]);

        $vendor = !empty($validated['vendor_id'])
            ? AccountsVendor::when($companyId, fn ($q) => $q->where('company_id', $companyId))->find($validated['vendor_id'])
            : null;

        $expense = DB::transaction(function () use ($validated, $document, $vendor, $user, $companyId) {
            $expense = AccountsExpense::create([
                'company_id' => $companyId,
                'vendor_id' => $vendor?->id,
                'vendor_name' => $vendor?->display_name ?? $vendor?->company_name ?? ($validated['vendor_name'] ?? null),
                'expense_type' => 'standard',
                'expense_date' => $validated['expense_date'],
                'expense_account' => $validated['expense_account'],
                'paid_through' => $validated['paid_through'] ?? null,
                'amount' => $validated['amount'],
                'currency' => strtoupper($validated['currency'] ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId)),
                'invoice_number' => $validated['invoice_number'] ?? null,
                'status' => 'recorded',
                'notes' => $validated['notes'] ?? null,
                'created_by' => $user?->id,
                'updated_by' => $user?->id,
            ]);

            foreach ($validated['items'] ?? [] as $item) {
                AccountsExpenseItem::create([
                    'expense_id' => $expense->id,
                    'expense_account' => $item['expense_account'],
                    'description' => $item['description'] ?? null,
                    'amount' => $item['amount'],
                ]);
            }

            AccountsDocumentAssociation::create([
                'document_id' => $document->id,
                'associable_type' => AccountsExpense::class,
                'associable_id' => $expense->id,
                'created_by' => $user?->id,
            ]);

            return $expense->load('items');
        });

        return $this->success($expense, 'Document converted to expense successfully', 201);
    }

    private function convertToBill(Request $request, AccountsDocument $document, ?User $user, ?int $companyId): JsonResponse
    {
        $validated = $request->validate([
            'vendor_id' => 'nullable|exists:accounts_vendors,id',
            'vendor_name' => 'required_without:vendor_id|string|max:255',
            'vendor_email' => 'nullable|email|max:255',
            'bill_number' => [
                'nullable',
                'string',
                'max:100',
                Rule::unique('accounts_bills', 'bill_number')
                    ->where(fn ($q) => $q->where('company_id', $companyId)->whereNull('deleted_at')),
            ],
            'bill_date' => 'required|date',
            'due_date' => 'nullable|date|after_or_equal:bill_date',
            'currency' => 'nullable|string|max:20',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.name' => 'required_without:items.*.item_name|string|max:255',
            'items.*.item_name' => 'required_without:items.*.name|string|max:255',
            'items.*.description' => 'nullable|string',
            'items.*.qty' => 'required_without:items.*.quantity|numeric|min:0.01',
            'items.*.quantity' => 'required_without:items.*.qty|numeric|min:0.01',
            'items.*.rate' => 'required|numeric|min:0',
            'items.*.tax' => 'nullable|numeric|min:0|max:100',
            'items.*.tax_rate' => 'nullable|numeric|min:0|max:100',
        ]);

        $vendor = !empty($validated['vendor_id'])
            ? AccountsVendor::when($companyId, fn ($q) => $q->where('company_id', $companyId))->find($validated['vendor_id'])
            : null;

        $bill = DB::transaction(function () use ($validated, $document, $vendor, $user, $companyId) {
            $subtotal = 0.0;
            $taxTotal = 0.0;
            $currency = strtoupper($validated['currency'] ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId));
            $linePayloads = [];

            foreach ($validated['items'] as $idx => $item) {
                $qty = (float) ($item['qty'] ?? $item['quantity']);
                $rate = (float) $item['rate'];
                $taxRate = (float) ($item['tax'] ?? $item['tax_rate'] ?? 0);
                $lineBase = round($qty * $rate, 2);
                $lineTax = round($lineBase * ($taxRate / 100), 2);
                $subtotal += $lineBase;
                $taxTotal += $lineTax;

                $linePayloads[] = [
                    'name' => $item['name'] ?? $item['item_name'],
                    'description' => $item['description'] ?? null,
                    'qty' => $qty,
                    'rate' => $rate,
                    'currency' => $currency,
                    'tax' => $taxRate,
                    'tax_amount' => $lineTax,
                    'amount' => round($lineBase + $lineTax, 2),
                    'sort_order' => $idx + 1,
                ];
            }

            $total = round($subtotal + $taxTotal, 2);
            $billNumber = $validated['bill_number'] ?? ('BILL-' . now()->format('YmdHis') . '-' . random_int(100, 999));

            $bill = AccountsBill::create([
                'company_id' => $companyId,
                'vendor_id' => $vendor?->id,
                'vendor_name' => $vendor?->display_name ?? $vendor?->company_name ?? $validated['vendor_name'],
                'vendor_email' => $vendor?->email ?? ($validated['vendor_email'] ?? null),
                'bill_number' => $billNumber,
                'bill_date' => $validated['bill_date'],
                'due_date' => $validated['due_date'] ?? $validated['bill_date'],
                'status' => 'open',
                'currency' => strtoupper($validated['currency'] ?? \App\Models\RegionalSetting::getDefaultCurrency($companyId)),
                'subtotal' => $subtotal,
                'tax_total' => $taxTotal,
                'total' => $total,
                'amount_paid' => 0,
                'balance_due' => $total,
                'notes' => $validated['notes'] ?? null,
                'created_by' => $user?->id,
                'updated_by' => $user?->id,
            ]);

            foreach ($linePayloads as $payload) {
                $payload['bill_id'] = $bill->id;
                AccountsBillItem::create($payload);
            }

            AccountsDocumentAssociation::create([
                'document_id' => $document->id,
                'associable_type' => AccountsBill::class,
                'associable_id' => $bill->id,
                'created_by' => $user?->id,
            ]);

            return $bill->load('items');
        });

        return $this->success($bill, 'Document converted to bill successfully', 201);
    }

    /**
     * Scope documents to company and folders visible to the current user.
     */
    private function visibleDocumentsQuery(?User $user, ?int $companyId): Builder
    {
        $query = AccountsDocument::query()
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'));

        if (AccountsDocumentFolder::userIsWorkspaceAdmin($user)) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($user) {
            $q->whereNull('folder_id')
                ->orWhereHas('folder', fn (Builder $fq) => $fq->visibleTo($user));
        });
    }

    private function findAccessibleDocument(int $id, ?User $user, ?int $companyId): ?AccountsDocument
    {
        return $this->visibleDocumentsQuery($user, $companyId)->find($id);
    }

    private function findAccessibleFolder(int $folderId, ?User $user, ?int $companyId): ?AccountsDocumentFolder
    {
        return AccountsDocumentFolder::query()
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
            ->visibleTo($user)
            ->find($folderId);
    }

    private function normalizeRequestInputs(Request $request): void
    {
        $aliases = [
            'inboxType' => 'inbox_type',
            'folderId' => 'folder_id',
            'bankAccountId' => 'bank_account_id',
            'fileName' => 'file_name',
            'documentIds' => 'document_ids',
            'entityType' => 'entity_type',
            'entityId' => 'entity_id',
            'targetType' => 'target_type',
            'expenseDate' => 'expense_date',
            'expenseAccount' => 'expense_account',
            'paidThrough' => 'paid_through',
            'vendorId' => 'vendor_id',
            'vendorName' => 'vendor_name',
            'vendorEmail' => 'vendor_email',
            'invoiceNumber' => 'invoice_number',
            'billNumber' => 'bill_number',
            'billDate' => 'bill_date',
            'dueDate' => 'due_date',
        ];

        $merge = [];
        foreach ($aliases as $from => $to) {
            if ($request->has($from) && !$request->has($to)) {
                $merge[$to] = $request->input($from);
            }
        }

        if (!empty($merge)) {
            $request->merge($merge);
        }
    }
}
