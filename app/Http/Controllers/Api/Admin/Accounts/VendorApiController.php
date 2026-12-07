<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\AccountsVendorExport;
use App\Http\Controllers\Api\Admin\Accounts\Concerns\HandlesDocumentAttachments;
use App\Http\Controllers\Api\ApiController;
use App\Imports\AccountsVendorImport;
use App\Models\AccountsVendor;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

class VendorApiController extends ApiController
{
    use HandlesDocumentAttachments;

    /**
     * Display a listing of vendors with search, filters & pagination.
     */
    public function index(Request $request): JsonResponse
    {
        $query = $this->buildFilteredQuery($request);

        // Return all options when requested without pagination (e.g. for dropdowns)
        if ($request->boolean('all')) {
            return $this->success($query->get());
        }

        $perPage = max(1, (int) $request->input('per_page', 15));
        return $this->success($query->paginate($perPage));
    }

    /**
     * Dropdown reference form options for the Create / Edit Vendor UI.
     */
    public function formOptions(): JsonResponse
    {
        return $this->success([
            'salutations' => [
                ['value' => 'Mr.', 'label' => 'Mr.'],
                ['value' => 'Mrs.', 'label' => 'Mrs.'],
                ['value' => 'Ms.', 'label' => 'Ms.'],
                ['value' => 'Miss', 'label' => 'Miss'],
                ['value' => 'Dr.', 'label' => 'Dr.'],
            ],
            'countries' => [
                'India',
                'United Arab Emirates',
                'United States',
                'Saudi Arabia',
                'Qatar',
                'Oman',
                'Kuwait',
                'Bahrain',
                'United Kingdom',
                'Canada',
                'Australia',
                'Singapore',
                'China',
                'Japan',
                'Russia',
                'Germany',
                'France',
            ],
            'languages' => [
                'English',
                'Hindi',
                'Arabic',
                'Spanish',
                'French',
                'German',
                'Tamil',
                'Telugu',
                'Marathi',
                'Gujarati',
                'Bengali',
                'Kannada',
                'Malayalam',
            ],
            'currencies' => [
                ['value' => 'INR', 'code' => 'INR', 'symbol' => '₹', 'label' => 'INR — Indian Rupee'],
                ['value' => 'USD', 'code' => 'USD', 'symbol' => '$', 'label' => 'USD — US Dollar'],
                ['value' => 'EUR', 'code' => 'EUR', 'symbol' => '€', 'label' => 'EUR — Euro'],
                ['value' => 'GBP', 'code' => 'GBP', 'symbol' => '£', 'label' => 'GBP — British Pound'],
                ['value' => 'AED', 'code' => 'AED', 'symbol' => 'AED', 'label' => 'AED — UAE Dirham'],
                ['value' => 'SAR', 'code' => 'SAR', 'symbol' => 'SAR', 'label' => 'SAR — Saudi Riyal'],
                ['value' => 'JPY', 'code' => 'JPY', 'symbol' => '¥', 'label' => 'JPY — Japanese Yen'],
                ['value' => 'RUB', 'code' => 'RUB', 'symbol' => '₽', 'label' => 'RUB — Russian Ruble'],
                ['value' => 'CNY', 'code' => 'CNY', 'symbol' => '¥', 'label' => 'CNY — Chinese Yuan'],
            ],
            'statuses' => [
                ['value' => 'active', 'label' => 'Active'],
                ['value' => 'inactive', 'label' => 'Inactive'],
            ],
            'payment_terms' => [
                ['value' => 'Due on receipt', 'label' => 'Due on receipt'],
                ['value' => 'Net 15', 'label' => 'Net 15'],
                ['value' => 'Net 30', 'label' => 'Net 30'],
                ['value' => 'Net 45', 'label' => 'Net 45'],
                ['value' => 'Net 60', 'label' => 'Net 60'],
            ],
        ]);
    }

    /**
     * Store a newly created vendor.
     */
    public function store(Request $request): JsonResponse
    {
        $this->normalizeRequestInputs($request);

        // Auto-generate display_name from name fields or company_name if omitted
        if (!$request->filled('display_name')) {
            $fallbackName = $request->input('name')
                ?: trim(implode(' ', array_filter([$request->input('first_name'), $request->input('last_name')])))
                ?: $request->input('company_name');

            if (!empty($fallbackName)) {
                $request->merge(['display_name' => $fallbackName]);
            }
        }

        $request->validate([
            'salutation'      => 'nullable|string|max:20',
            'first_name'      => 'nullable|string|max:100',
            'last_name'       => 'nullable|string|max:100',
            'company_name'    => 'nullable|string|max:255',
            'display_name'    => 'required|string|max:255',
            'email'           => 'nullable|email|max:255',
            'country'         => 'nullable|string|max:100',
            'work_phone'      => 'nullable|string|max:50',
            'phone'           => 'nullable|string|max:50',
            'mobile'          => 'nullable|string|max:50',
            'vendor_language' => 'nullable|string|max:50',
            'gstin_pan'       => 'nullable|string|max:50',
            'currency'        => 'nullable|string|max:20',
            'opening_balance' => 'nullable|numeric',
            'payment_terms'   => 'nullable|string|max:100',
            'status'          => 'nullable|in:active,inactive,Active,Inactive',
            'remarks'         => 'nullable|string',
            'attachment_document_id' => 'nullable|integer|exists:accounts_documents,id',
        ]);

        $user = auth('api')->user();
        $attachmentDocument = null;
        if ($request->filled('attachment_document_id')) {
            $attachmentDocument = $this->resolveAccessibleDocument((int) $request->input('attachment_document_id'), $user);
            if (!$attachmentDocument) {
                return $this->error('Selected document was not found or is not accessible.', 422);
            }
        }
        $displayName = trim((string) $request->input('display_name'));
        $workPhone = $request->input('work_phone') ?? $request->input('phone');

        $vendor = AccountsVendor::create([
            'company_id'      => $user?->company_id,
            'salutation'      => $request->input('salutation'),
            'first_name'      => $request->input('first_name'),
            'last_name'       => $request->input('last_name'),
            'company_name'    => $request->input('company_name'),
            'display_name'    => $displayName,
            'name'            => $displayName,
            'email'           => $request->input('email'),
            'country'         => $request->input('country') ?: 'India',
            'work_phone'      => $workPhone,
            'phone'           => $workPhone,
            'mobile'          => $request->input('mobile'),
            'vendor_language' => $request->input('vendor_language') ?: 'English',
            'gstin_pan'       => $request->input('gstin_pan'),
            'currency'        => strtoupper($request->input('currency') ?: 'INR'),
            'opening_balance' => (float) ($request->input('opening_balance') ?? 0),
            'payment_terms'   => $request->input('payment_terms') ?: 'Due on receipt',
            'status'          => strtolower((string) $request->input('status', 'active')) === 'inactive' ? 'inactive' : 'active',
            'remarks'         => $request->input('remarks'),
            'source'          => 'user',
            'created_by'      => $user?->id,
        ]);

        if ($attachmentDocument) {
            $this->syncAttachmentDocument($vendor, $attachmentDocument->id, $user?->id);
        }

        return $this->success($vendor->load('documents'), 'Vendor created successfully', 201);
    }

    /**
     * Display the specified vendor.
     */
    public function show($id): JsonResponse
    {
        $query = AccountsVendor::with(['documents', 'company', 'creator', 'updater']);
        $this->scopeCompany($query, auth('api')->user());

        $vendor = $query->find($id);
        if (!$vendor) {
            return $this->error('Vendor not found', 404);
        }

        return $this->success($vendor);
    }

    /**
     * Update the specified vendor.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $query = AccountsVendor::query();
        $this->scopeCompany($query, auth('api')->user());

        $vendor = $query->find($id);
        if (!$vendor) {
            return $this->error('Vendor not found', 404);
        }

        $this->normalizeRequestInputs($request);

        $request->validate([
            'salutation'      => 'nullable|string|max:20',
            'first_name'      => 'nullable|string|max:100',
            'last_name'       => 'nullable|string|max:100',
            'company_name'    => 'nullable|string|max:255',
            'display_name'    => 'nullable|string|max:255',
            'name'            => 'nullable|string|max:255',
            'email'           => 'nullable|email|max:255',
            'country'         => 'nullable|string|max:100',
            'work_phone'      => 'nullable|string|max:50',
            'phone'           => 'nullable|string|max:50',
            'mobile'          => 'nullable|string|max:50',
            'vendor_language' => 'nullable|string|max:50',
            'gstin_pan'       => 'nullable|string|max:50',
            'currency'        => 'nullable|string|max:20',
            'opening_balance' => 'nullable|numeric',
            'payment_terms'   => 'nullable|string|max:100',
            'status'          => 'nullable|in:active,inactive,Active,Inactive',
            'remarks'         => 'nullable|string',
            'attachment_document_id' => 'nullable|integer|exists:accounts_documents,id',
        ]);

        $user = auth('api')->user();
        $hasDocumentParam = $request->exists('attachment_document_id');
        $attachmentDocumentId = $hasDocumentParam ? ($request->input('attachment_document_id') ? (int) $request->input('attachment_document_id') : null) : null;
        if ($attachmentDocumentId !== null && !$this->resolveAccessibleDocument($attachmentDocumentId, $user)) {
            return $this->error('Selected document was not found or is not accessible.', 422);
        }

        $displayName = $request->filled('display_name')
            ? trim((string) $request->input('display_name'))
            : ($request->filled('name') ? trim((string) $request->input('name')) : $vendor->display_name);

        $hasWorkPhone = $request->has('work_phone') || $request->has('phone');
        $workPhone = $hasWorkPhone
            ? ($request->input('work_phone') ?? $request->input('phone'))
            : $vendor->work_phone;

        $vendor->update([
            'salutation'      => $request->has('salutation') ? $request->input('salutation') : $vendor->salutation,
            'first_name'      => $request->has('first_name') ? $request->input('first_name') : $vendor->first_name,
            'last_name'       => $request->has('last_name') ? $request->input('last_name') : $vendor->last_name,
            'company_name'    => $request->has('company_name') ? $request->input('company_name') : $vendor->company_name,
            'display_name'    => $displayName,
            'name'            => $displayName,
            'email'           => $request->has('email') ? $request->input('email') : $vendor->email,
            'country'         => $request->filled('country') ? $request->input('country') : ($vendor->country ?? 'India'),
            'work_phone'      => $workPhone,
            'phone'           => $workPhone,
            'mobile'          => $request->has('mobile') ? $request->input('mobile') : $vendor->mobile,
            'vendor_language' => $request->filled('vendor_language') ? $request->input('vendor_language') : ($vendor->vendor_language ?? 'English'),
            'gstin_pan'       => $request->has('gstin_pan') ? $request->input('gstin_pan') : $vendor->gstin_pan,
            'currency'        => $request->filled('currency') ? strtoupper((string) $request->input('currency')) : ($vendor->currency ?? 'INR'),
            'opening_balance' => $request->has('opening_balance') ? (float) $request->input('opening_balance') : $vendor->opening_balance,
            'payment_terms'   => $request->filled('payment_terms') ? $request->input('payment_terms') : ($vendor->payment_terms ?? 'Due on receipt'),
            'status'          => $request->has('status') ? (strtolower((string) $request->input('status')) === 'inactive' ? 'inactive' : 'active') : $vendor->status,
            'remarks'         => $request->has('remarks') ? $request->input('remarks') : $vendor->remarks,
            'updated_by'      => $user?->id,
        ]);

        if ($hasDocumentParam) {
            $this->syncAttachmentDocument($vendor, $attachmentDocumentId, $user?->id, true);
        }

        return $this->success($vendor->fresh(['documents']), 'Vendor updated successfully');
    }

    /**
     * Delete the specified vendor (soft delete).
     */
    public function destroy($id): JsonResponse
    {
        $query = AccountsVendor::query();
        $this->scopeCompany($query, auth('api')->user());

        $vendor = $query->find($id);
        if (!$vendor) {
            return $this->error('Vendor not found', 404);
        }

        $vendor->delete();
        return $this->success(null, 'Vendor deleted successfully');
    }

    /**
     * Unified Export for Accounts Vendors (supports format=xlsx, csv, pdf).
     */
    public function export(Request $request)
    {
        $this->authenticateFromToken($request);

        $format = strtolower((string) $request->input('format', 'xlsx'));
        if ($format === 'pdf') {
            return $this->exportPdf($request);
        }

        return $this->exportExcel($request);
    }

    /**
     * Export Accounts Vendors to Excel or CSV.
     */
    public function exportExcel(Request $request)
    {
        $this->authenticateFromToken($request);

        $vendors = $this->buildFilteredQuery($request)->get();
        $rows = $this->prepareExportRows($vendors);
        $filename = 'accounts_vendors_' . now()->format('YmdHis');

        $format = strtolower((string) $request->input('format', 'xlsx'));
        if ($format === 'csv') {
            return Excel::download(new AccountsVendorExport($rows), $filename . '.csv', \Maatwebsite\Excel\Excel::CSV);
        }

        return Excel::download(new AccountsVendorExport($rows), $filename . '.xlsx', \Maatwebsite\Excel\Excel::XLSX);
    }

    /**
     * Export Accounts Vendors to PDF.
     * Supports dynamic columns via columns[] query parameter to prevent table congestion.
     */
    public function exportPdf(Request $request)
    {
        $this->authenticateFromToken($request);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $vendors = $this->buildFilteredQuery($request)->get();
        $requestedColumns = $request->input('columns');

        if (!empty($requestedColumns) && is_array($requestedColumns)) {
            [$headings, $rows] = $this->prepareCustomPdfRows($vendors, $requestedColumns);
        } else {
            $export = new AccountsVendorExport($this->prepareExportRows($vendors));
            $headings = $export->headings();
            $rows = $export->array();
        }

        $filename = 'accounts_vendors_' . now()->format('YmdHis') . '.pdf';

        $pdf = Pdf::loadView('reports.generic_pdf', [
            'data'     => $rows,
            'headings' => $headings,
            'title'    => 'Accounts Vendors Report',
        ])->setPaper('a4', 'landscape');

        return $pdf->download($filename);
    }

    /**
     * Download a sample import template for Vendors (CSV or XLSX).
     */
    public function downloadTemplate(Request $request)
    {
        $this->authenticateFromToken($request);

        $sampleRows = [
            [
                'Acme Supplies',
                'Mr.',
                'Rahul',
                'Sharma',
                'Acme Supplies Pvt Ltd',
                'accounts@acmesupplies.com',
                'India',
                '+91 22 23456789',
                '+91 9876543210',
                'English',
                '27AAACA1234A1Z5',
                'INR',
                '0.00',
                'Due on receipt',
                'active',
                'import',
                'Preferred hardware vendor',
            ],
        ];

        $format = strtolower((string) $request->input('format', 'csv'));
        if ($format === 'xlsx') {
            return Excel::download(new AccountsVendorExport($sampleRows), 'vendors_import_template.xlsx', \Maatwebsite\Excel\Excel::XLSX);
        }

        return Excel::download(new AccountsVendorExport($sampleRows), 'vendors_import_template.csv', \Maatwebsite\Excel\Excel::CSV);
    }

    /**
     * Import Accounts Vendors from an Excel or CSV file.
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt',
        ]);

        $user = auth('api')->user();
        $importer = new AccountsVendorImport($user?->company_id, $user?->id);

        try {
            Excel::import($importer, $request->file('file'));

            return $this->success([
                'imported_count' => $importer->getImportedCount(),
                'skipped_count'  => $importer->getSkippedCount(),
                'errors'         => $importer->getErrors(),
            ], 'Vendors imported successfully.');
        } catch (\Throwable $e) {
            return $this->error('Failed to import vendors: ' . $e->getMessage(), 422);
        }
    }

    // ── Private Helpers ────────────────────────────────────────────────────────

    private function buildFilteredQuery(Request $request)
    {
        $query = AccountsVendor::with('documents')->latest();
        $this->scopeCompany($query, auth('api')->user());

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('display_name', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%")
                    ->orWhere('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('company_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('work_phone', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('mobile', 'like', "%{$search}%")
                    ->orWhere('country', 'like', "%{$search}%")
                    ->orWhere('gstin_pan', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $status = strtolower((string) $request->status);
            if ($status !== 'all') {
                $query->where('status', $status);
            }
        }

        if ($request->filled('source')) {
            $query->where('source', strtolower((string) $request->source));
        }

        if ($request->filled('country')) {
            $query->where('country', $request->country);
        }

        if ($request->filled('currency')) {
            $query->where('currency', strtoupper((string) $request->currency));
        }

        return $query;
    }

    private function scopeCompany($query, $user): void
    {
        if ($user && $user->company_id) {
            $query->where(function ($q) use ($user) {
                $q->where('company_id', $user->company_id)
                    ->orWhereNull('company_id');
            });
        }
    }

    private function normalizeRequestInputs(Request $request): void
    {
        $aliases = [
            'firstName'      => 'first_name',
            'lastName'       => 'last_name',
            'companyName'    => 'company_name',
            'displayName'    => 'display_name',
            'emailAddress'   => 'email',
            'workPhone'      => 'work_phone',
            'vendorLanguage' => 'vendor_language',
            'language'       => 'vendor_language',
            'gstinPan'       => 'gstin_pan',
            'pan'            => 'gstin_pan',
            'openingBalance' => 'opening_balance',
            'paymentTerms'   => 'payment_terms',
            'internalNotes'  => 'remarks',
            'internal_notes' => 'remarks',
            'attachmentDocumentId' => 'attachment_document_id',
        ];

        $merged = [];
        foreach ($aliases as $from => $to) {
            if ($request->has($from) && !$request->has($to)) {
                $merged[$to] = $request->input($from);
            }
        }

        if (!empty($merged)) {
            $request->merge($merged);
        }
    }

    private function prepareExportRows($vendors): array
    {
        $rows = [];
        foreach ($vendors as $v) {
            $rows[] = [
                $v->display_name ?: ($v->name ?? '-'),
                $v->salutation ?? '',
                $v->first_name ?? '',
                $v->last_name ?? '',
                $v->company_name ?? '',
                $v->email ?? '',
                $v->country ?? 'India',
                $v->work_phone ?? ($v->phone ?? ''),
                $v->mobile ?? '',
                $v->vendor_language ?? 'English',
                $v->gstin_pan ?? '',
                $v->currency ?? 'INR',
                number_format((float) ($v->opening_balance ?? 0), 2, '.', ''),
                $v->payment_terms ?? 'Due on receipt',
                $v->status ?? 'active',
                $v->source ?? 'user',
                $v->remarks ?? '',
            ];
        }

        return $rows;
    }

    private function prepareCustomPdfRows($vendors, array $requestedColumns): array
    {
        $headings = [];
        $columnKeys = [];

        foreach ($requestedColumns as $col) {
            $colName = trim((string) $col);
            if ($colName === '') {
                continue;
            }
            $headings[] = $colName;
            $columnKeys[] = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $colName));
        }

        if (empty($headings)) {
            $export = new AccountsVendorExport($this->prepareExportRows($vendors));
            return [$export->headings(), $export->array()];
        }

        $rows = [];
        foreach ($vendors as $v) {
            $currencyCode = strtoupper($v->currency ?? 'INR');
            $currencySymbol = $this->getCurrencySymbol($currencyCode);
            $openingBalanceVal = (float) ($v->opening_balance ?? 0);

            $row = [];
            foreach ($columnKeys as $normKey) {
                $row[] = match ($normKey) {
                    'name', 'displayname', 'vendorname', 'vendor' => $v->display_name ?: ($v->name ?? '-'),
                    'salutation' => $v->salutation ?? '',
                    'firstname' => $v->first_name ?? '',
                    'lastname' => $v->last_name ?? '',
                    'companyname', 'company' => $v->company_name ?? '',
                    'email', 'emailaddress' => $v->email ?? '',
                    'country' => $v->country ?? 'India',
                    'phone', 'workphone' => $v->work_phone ?? ($v->phone ?? ($v->mobile ?? '')),
                    'mobile', 'mobilephone' => $v->mobile ?? '',
                    'vendorlanguage', 'language' => $v->vendor_language ?? 'English',
                    'gstinpan', 'gstin', 'pan', 'taxid', 'taxidpan' => $v->gstin_pan ?? '',
                    'currency', 'basecurrency' => $currencyCode,
                    'openingbalance', 'payables', 'payablesbcy' => $currencySymbol . number_format($openingBalanceVal, 2),
                    'paymentterms' => $v->payment_terms ?? 'Due on receipt',
                    'status', 'vendorstatus' => ucfirst($v->status ?? 'active'),
                    'source', 'vendorsource' => $v->source ?? 'user',
                    'remarks', 'notes', 'internalnotes' => $v->remarks ?? '',
                    'createdat', 'created' => $v->created_at ? $v->created_at->format('Y-m-d') : '-',
                    default => $v->{$normKey} ?? ($v->getAttribute($normKey) ?? '-')
                };
            }
            $rows[] = $row;
        }

        return [$headings, $rows];
    }

    private function getCurrencySymbol(?string $currencyCode): string
    {
        $code = strtoupper(trim((string) $currencyCode));

        return match ($code) {
            'INR' => '₹',
            'USD' => '$',
            'EUR' => '€',
            'GBP' => '£',
            'AED' => 'AED ',
            'SAR' => 'SAR ',
            'JPY' => '¥',
            'RUB' => '₽',
            'CNY' => '¥',
            'CAD' => 'CA$',
            'AUD' => 'A$',
            'SGD' => 'S$',
            default => $code ? ($code . ' ') : '₹',
        };
    }

    private function authenticateFromToken(Request $request): void
    {
        if (!$request->bearerToken() && $request->has('token')) {
            try {
                $user = auth('api')->setToken($request->token)->user();
                if ($user) {
                    auth('api')->setUser($user);
                }
            } catch (\Throwable $e) {
                // Ignore
            }
        }

        if (!auth('api')->check()) {
            abort(403, 'Forbidden - Access denied. Please provide a valid token.');
        }
    }
}
