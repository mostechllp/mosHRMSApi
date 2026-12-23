<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Exports\DeliveryChallanExport;
use App\Http\Controllers\Api\ApiController;
use App\Imports\DeliveryChallanImport;
use App\Models\AccountsCustomer;
use App\Models\AccountsItem;
use App\Models\DeliveryChallan;
use App\Models\DeliveryChallanItem;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

class DeliveryChallanApiController extends ApiController
{
    /**
     * Display a listing of delivery challans with filters and pagination.
     */
    public function index(Request $request): JsonResponse
    {
        $query = $this->buildFilteredQuery($request);

        $perPage = max(1, (int) $request->input('per_page', 15));
        $challans = $query->paginate($perPage);

        return $this->success($challans);
    }

    /**
     * Fetch customers specifically for the Delivery Challan module (with search, status filter & pagination or full list).
     */
    public function customers(Request $request): JsonResponse
    {
        $user = auth('api')->user();

        $query = AccountsCustomer::query()->latest();

        if ($user && $user->company_id) {
            $query->where(function ($q) use ($user) {
                $q->where('company_id', $user->company_id)->orWhereNull('company_id');
            });
        }

        // Search by name, company, email, phone
        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('display_name', 'like', "%{$search}%")
                    ->orWhere('company_name', 'like', "%{$search}%")
                    ->orWhere('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('mobile', 'like', "%{$search}%");
            });
        }

        // Status filter (default to active if not explicitly specified)
        if ($request->filled('status')) {
            $query->where('status', strtolower($request->status));
        } else {
            $query->where(function ($q) {
                $q->where('status', 'active')->orWhereNull('status');
            });
        }

        // Return full list when all=true (ideal for dropdowns / select boxes)
        if ($request->boolean('all', true)) {
            $customers = $query->select([
                'id',
                'display_name',
                'company_name',
                'email',
                'work_phone',
                'mobile',
                'base_currency',
                'billing_attention',
                'billing_street1',
                'billing_city',
                'billing_state',
                'billing_pin_code',
                'shipping_attention',
                'shipping_street1',
                'shipping_city',
                'shipping_state',
                'shipping_pin_code',
                'status',
            ])->get();

            return $this->success($customers);
        }

        $perPage = max(1, (int) $request->input('per_page', 15));
        return $this->success($query->paginate($perPage));
    }

    /**
     * Dropdown / form options for creating or editing a delivery challan.
     * Auto-generates next challan number (e.g. DC-5486) and provides customers & items.
     */
    public function formOptions(Request $request): JsonResponse
    {
        $user = auth('api')->user();

        // Active customers
        $customers = AccountsCustomer::query()
            ->where(function ($q) use ($user) {
                if ($user && $user->company_id) {
                    $q->where('company_id', $user->company_id)->orWhereNull('company_id');
                }
            })
            ->where(function ($q) {
                $q->where('status', 'active')->orWhereNull('status');
            })
            ->select('id', 'display_name', 'company_name', 'email', 'mobile', 'base_currency')
            ->get();

        // Active items
        $items = AccountsItem::query()
            ->where(function ($q) use ($user) {
                if ($user && $user->company_id) {
                    $q->where('company_id', $user->company_id)->orWhereNull('company_id');
                }
            })
            ->where('status', 'active')
            ->select('id', 'name', 'type', 'selling_price', 'selling_currency', 'sales_description')
            ->get();

        // Generate next challan number
        $lastChallan = DeliveryChallan::where(function ($q) use ($user) {
            if ($user && $user->company_id) {
                $q->where('company_id', $user->company_id)->orWhereNull('company_id');
            }
        })->latest('id')->first();

        $nextNumber = 'DC-1001';
        if ($lastChallan && preg_match('/DC-(\d+)/i', $lastChallan->challan_number, $matches)) {
            $nextSeq = (int) $matches[1] + 1;
            $nextNumber = 'DC-' . $nextSeq;
        }

        $challanTypes = [
            'Job work',
            'Supply on approval',
            'Supply of liquid gas',
            'Others',
        ];

        return $this->success([
            'next_challan_number' => $nextNumber,
            'challan_types'       => $challanTypes,
            'customers'           => $customers,
            'items'               => $items,
            'currencies'          => ['INR', 'USD', 'EUR', 'GBP', 'AED', 'SAR'],
            'default_notes'       => 'Thanks for your business.',
            'default_terms'       => 'Goods once sold will not be taken back.',
        ]);
    }

    /**
     * Store a newly created delivery challan with multiple items.
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'customer_id'          => 'required_without:customerId|numeric',
            'customerId'           => 'nullable|numeric',
            'challan_number'       => 'required_without:challanNumber|string|max:100',
            'challanNumber'        => 'nullable|string|max:100',
            'challan_date'         => 'required_without:challanDate|date',
            'challanDate'          => 'nullable|date',
            'challan_type'         => 'nullable|string|max:100',
            'challanType'          => 'nullable|string|max:100',
            'subject'              => 'nullable|string',
            'items'                => 'required|array|min:1',
            'items.*.item_name'    => 'required_without:items.*.itemName|string|max:255',
            'items.*.itemName'     => 'nullable|string|max:255',
            'items.*.quantity'     => 'nullable|numeric|min:0.01',
            'items.*.rate'         => 'nullable|numeric|min:0',
            'items.*.gst_rate'     => 'nullable|numeric|min:0',
            'customer_notes'       => 'nullable|string',
            'customerNotes'        => 'nullable|string',
            'terms_and_conditions' => 'nullable|string',
            'termsAndConditions'   => 'nullable|string',
            'status'               => 'nullable|string|max:50',
        ]);

        $user = auth('api')->user();

        $customerId = $request->input('customerId') ?? $request->input('customer_id');
        $customer = AccountsCustomer::find($customerId);

        $challanNumber = $request->input('challanNumber') ?? $request->input('challan_number');
        $challanDate = $request->input('challanDate') ?? $request->input('challan_date');
        $challanType = $request->input('challanType') ?? $request->input('challan_type', 'Job work');
        $currency = $request->input('currency', $customer?->base_currency ?? \App\Models\RegionalSetting::getDefaultCurrency($user?->company_id));

        DB::beginTransaction();
        try {
            $challan = DeliveryChallan::create([
                'company_id'           => $user?->company_id,
                'customer_id'          => $customerId,
                'customer_name'        => $customer?->display_name ?? $request->input('customer_name'),
                'challan_number'       => $challanNumber,
                'challan_date'         => $challanDate,
                'challan_type'         => $challanType,
                'subject'              => $request->input('subject'),
                'customer_notes'       => $request->input('customerNotes') ?? $request->input('customer_notes', 'Thanks for your business.'),
                'terms_and_conditions' => $request->input('termsAndConditions') ?? $request->input('terms_and_conditions', 'Goods once sold will not be taken back.'),
                'currency'             => $currency,
                'status'               => strtolower($request->input('status', 'draft')),
                'source'               => 'user',
                'created_by'           => $user?->id,
            ]);

            $subtotal = 0.00;
            $totalGst = 0.00;

            foreach ($request->input('items', []) as $it) {
                $itemName = $it['itemName'] ?? $it['item_name'];
                $itemId = $it['itemId'] ?? ($it['item_id'] ?? null);
                $qty = (float) ($it['quantity'] ?? ($it['qty'] ?? 1));
                $rate = (float) ($it['rate'] ?? 0);
                $gstRate = (float) ($it['gstRate'] ?? ($it['gst_rate'] ?? ($it['gst'] ?? 0)));
                $itemCurrency = $it['currency'] ?? $currency;
                $desc = $it['description'] ?? null;

                $lineNet = $qty * $rate;
                $lineGst = $lineNet * ($gstRate / 100);
                $lineTotal = $lineNet + $lineGst;

                $subtotal += $lineNet;
                $totalGst += $lineGst;

                DeliveryChallanItem::create([
                    'delivery_challan_id' => $challan->id,
                    'item_id'             => $itemId,
                    'item_name'           => $itemName,
                    'description'         => $desc,
                    'quantity'            => $qty,
                    'rate'                => $rate,
                    'currency'            => $itemCurrency,
                    'gst_rate'            => $gstRate,
                    'gst_amount'          => $lineGst,
                    'amount'              => $lineTotal,
                ]);
            }

            $challan->update([
                'subtotal'   => $subtotal,
                'gst_amount' => $totalGst,
                'total'      => $subtotal + $totalGst,
            ]);

            DB::commit();

            return $this->success($challan->load(['items', 'customer']), 'Delivery challan created successfully', 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            return $this->error('Failed to create delivery challan: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Display the specified delivery challan.
     */
    public function show($id): JsonResponse
    {
        $challan = DeliveryChallan::with(['items.item', 'customer', 'creator', 'updater'])->find($id);
        if (!$challan) {
            return $this->error('Delivery challan not found', 404);
        }

        return $this->success($challan);
    }

    /**
     * Update the specified delivery challan and its line items.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $challan = DeliveryChallan::find($id);
        if (!$challan) {
            return $this->error('Delivery challan not found', 404);
        }

        $user = auth('api')->user();

        DB::beginTransaction();
        try {
            $customerId = $request->input('customerId') ?? $request->input('customer_id', $challan->customer_id);
            $customer = $customerId ? AccountsCustomer::find($customerId) : null;

            $challan->update([
                'customer_id'          => $customerId,
                'customer_name'        => $customer?->display_name ?? ($request->input('customer_name', $challan->customer_name)),
                'challan_number'       => $request->input('challanNumber') ?? $request->input('challan_number', $challan->challan_number),
                'challan_date'         => $request->input('challanDate') ?? $request->input('challan_date', $challan->challan_date),
                'challan_type'         => $request->input('challanType') ?? $request->input('challan_type', $challan->challan_type),
                'subject'              => $request->input('subject', $challan->subject),
                'customer_notes'       => $request->input('customerNotes') ?? $request->input('customer_notes', $challan->customer_notes),
                'terms_and_conditions' => $request->input('termsAndConditions') ?? $request->input('terms_and_conditions', $challan->terms_and_conditions),
                'currency'             => $request->input('currency', $challan->currency),
                'status'               => strtolower($request->input('status', $challan->status)),
                'updated_by'           => $user?->id,
            ]);

            if ($request->has('items') && is_array($request->input('items'))) {
                $challan->items()->delete();

                $subtotal = 0.00;
                $totalGst = 0.00;

                foreach ($request->input('items') as $it) {
                    $itemName = $it['itemName'] ?? $it['item_name'];
                    if (empty($itemName)) continue;

                    $itemId = $it['itemId'] ?? ($it['item_id'] ?? null);
                    $qty = (float) ($it['quantity'] ?? ($it['qty'] ?? 1));
                    $rate = (float) ($it['rate'] ?? 0);
                    $gstRate = (float) ($it['gstRate'] ?? ($it['gst_rate'] ?? ($it['gst'] ?? 0)));
                    $itemCurrency = $it['currency'] ?? $challan->currency;
                    $desc = $it['description'] ?? null;

                    $lineNet = $qty * $rate;
                    $lineGst = $lineNet * ($gstRate / 100);
                    $lineTotal = $lineNet + $lineGst;

                    $subtotal += $lineNet;
                    $totalGst += $lineGst;

                    DeliveryChallanItem::create([
                        'delivery_challan_id' => $challan->id,
                        'item_id'             => $itemId,
                        'item_name'           => $itemName,
                        'description'         => $desc,
                        'quantity'            => $qty,
                        'rate'                => $rate,
                        'currency'            => $itemCurrency,
                        'gst_rate'            => $gstRate,
                        'gst_amount'          => $lineGst,
                        'amount'              => $lineTotal,
                    ]);
                }

                $challan->update([
                    'subtotal'   => $subtotal,
                    'gst_amount' => $totalGst,
                    'total'      => $subtotal + $totalGst,
                ]);
            }

            DB::commit();

            return $this->success($challan->fresh(['items', 'customer']), 'Delivery challan updated successfully');
        } catch (\Throwable $e) {
            DB::rollBack();
            return $this->error('Failed to update delivery challan: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Delete the specified delivery challan.
     */
    public function destroy($id): JsonResponse
    {
        $challan = DeliveryChallan::find($id);
        if (!$challan) {
            return $this->error('Delivery challan not found', 404);
        }

        $challan->delete();
        return $this->success(null, 'Delivery challan deleted successfully');
    }

    /**
     * Unified Export (supports format=xlsx, csv, pdf).
     */
    public function export(Request $request)
    {
        $this->authenticateFromToken($request);

        $format = strtolower($request->input('format', 'xlsx'));
        if ($format === 'pdf') {
            return $this->exportPdf($request);
        }

        return $this->exportExcel($request);
    }

    /**
     * Export to Excel or CSV.
     */
    public function exportExcel(Request $request)
    {
        $this->authenticateFromToken($request);

        $challans = $this->buildFilteredQuery($request)->get();
        $rows = $this->prepareExportRows($challans);
        $filename = 'delivery_challans_' . now()->format('YmdHis');

        $format = strtolower($request->input('format', 'xlsx'));
        if ($format === 'csv') {
            return Excel::download(new DeliveryChallanExport($rows), $filename . '.csv', \Maatwebsite\Excel\Excel::CSV);
        }

        return Excel::download(new DeliveryChallanExport($rows), $filename . '.xlsx', \Maatwebsite\Excel\Excel::XLSX);
    }

    /**
     * Export to PDF with support for dynamic column parameters.
     */
    public function exportPdf(Request $request)
    {
        $this->authenticateFromToken($request);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $challans = $this->buildFilteredQuery($request)->get();
        $requestedColumns = $request->input('columns');

        if (!empty($requestedColumns) && is_array($requestedColumns)) {
            [$headings, $rows] = $this->prepareCustomPdfRows($challans, $requestedColumns);
        } else {
            $export = new DeliveryChallanExport($this->prepareExportRows($challans));
            $headings = $export->headings();
            $rows = $export->array();
        }

        $filename = 'delivery_challans_' . now()->format('YmdHis') . '.pdf';

        $pdf = Pdf::loadView('reports.generic_pdf', [
            'data'     => $rows,
            'headings' => $headings,
            'title'    => 'Delivery Challans Report',
        ])->setPaper('a4', 'landscape');

        return $pdf->download($filename);
    }

    /**
     * Import Delivery Challans from Excel / CSV.
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt',
        ]);

        $user = auth('api')->user();
        $companyId = $user?->company_id;
        $createdBy = $user?->id;

        $importer = new DeliveryChallanImport($companyId, $createdBy);

        try {
            Excel::import($importer, $request->file('file'));

            return $this->success([
                'imported_count' => $importer->getImportedCount(),
                'skipped_count'  => $importer->getSkippedCount(),
                'errors'         => $importer->getErrors(),
            ], 'Delivery challans imported successfully.');
        } catch (\Throwable $e) {
            return $this->error('Failed to import delivery challans: ' . $e->getMessage(), 422);
        }
    }

    // ── Private Helpers ────────────────────────────────────────────────────────

    private function buildFilteredQuery(Request $request)
    {
        $query = DeliveryChallan::query()->latest()->with(['customer', 'items']);

        $user = auth('api')->user();
        if ($user && $user->company_id) {
            $query->where(function ($q) use ($user) {
                $q->where('company_id', $user->company_id)
                    ->orWhereNull('company_id');
            });
        }

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('challan_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('subject', 'like', "%{$search}%")
                    ->orWhereHas('items', function ($iq) use ($search) {
                        $iq->where('item_name', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->customer_id);
        }

        if ($request->filled('status')) {
            $query->where('status', strtolower($request->status));
        }

        if ($request->filled('challan_type')) {
            $query->where('challan_type', $request->challan_type);
        }

        return $query;
    }

    private function prepareExportRows($challans): array
    {
        $rows = [];
        foreach ($challans as $c) {
            $items = $c->items;
            if ($items->isEmpty()) {
                $rows[] = [
                    $c->challan_number,
                    $c->challan_date ? $c->challan_date->format('Y-m-d') : '-',
                    $c->customer?->display_name ?? ($c->customer_name ?? '-'),
                    $c->challan_type ?? 'Job work',
                    $c->subject ?? '',
                    '-',
                    '',
                    0,
                    0,
                    $c->currency ?? \App\Models\RegionalSetting::getDefaultCurrency(),
                    0,
                    0,
                    0,
                    number_format((float) ($c->subtotal ?? 0), 2),
                    number_format((float) ($c->gst_amount ?? 0), 2),
                    number_format((float) ($c->total ?? 0), 2),
                    $c->status ?? 'draft',
                    $c->customer_notes ?? '',
                    $c->terms_and_conditions ?? '',
                ];
                continue;
            }

            foreach ($items as $it) {
                $rows[] = [
                    $c->challan_number,
                    $c->challan_date ? $c->challan_date->format('Y-m-d') : '-',
                    $c->customer?->display_name ?? ($c->customer_name ?? '-'),
                    $c->challan_type ?? 'Job work',
                    $c->subject ?? '',
                    $it->item_name ?? '-',
                    $it->description ?? '',
                    (float) ($it->quantity ?? 1),
                    number_format((float) ($it->rate ?? 0), 2),
                    $it->currency ?? ($c->currency ?? \App\Models\RegionalSetting::getDefaultCurrency()),
                    (float) ($it->gst_rate ?? 0),
                    number_format((float) ($it->gst_amount ?? 0), 2),
                    number_format((float) ($it->amount ?? 0), 2),
                    number_format((float) ($c->subtotal ?? 0), 2),
                    number_format((float) ($c->gst_amount ?? 0), 2),
                    number_format((float) ($c->total ?? 0), 2),
                    $c->status ?? 'draft',
                    $c->customer_notes ?? '',
                    $c->terms_and_conditions ?? '',
                ];
            }
        }
        return $rows;
    }

    private function prepareCustomPdfRows($challans, array $requestedColumns): array
    {
        $headings = [];
        $columnKeys = [];

        foreach ($requestedColumns as $col) {
            $colName = trim((string) $col);
            if ($colName === '') continue;
            $headings[] = $colName;
            $columnKeys[] = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $colName));
        }

        if (empty($headings)) {
            $export = new DeliveryChallanExport($this->prepareExportRows($challans));
            return [$export->headings(), $export->array()];
        }

        $rows = [];
        foreach ($challans as $c) {
            $sym = $this->getCurrencySymbol($c->currency ?? \App\Models\RegionalSetting::getDefaultCurrency());
            $customerName = $c->customer?->display_name ?? ($c->customer_name ?? '-');
            $itemCount = $c->items->count();
            $itemSummary = $c->items->map(fn($it) => $it->item_name . ' (x' . (float) $it->quantity . ')')->join(', ');

            $row = [];
            foreach ($columnKeys as $normKey) {
                $row[] = match ($normKey) {
                    'challannumber', 'challan', 'challanno' => $c->challan_number,
                    'challandate', 'date' => $c->challan_date ? $c->challan_date->format('Y-m-d') : '-',
                    'customername', 'customer' => $customerName,
                    'challantype', 'type' => $c->challan_type ?? 'Job work',
                    'subject' => $c->subject ?? '',
                    'items', 'itemsummary' => $itemSummary ?: '-',
                    'itemcount' => (string) $itemCount,
                    'subtotal' => $sym . number_format((float) ($c->subtotal ?? 0), 2),
                    'gst', 'gstamount', 'totalgst' => $sym . number_format((float) ($c->gst_amount ?? 0), 2),
                    'total', 'totalbcy', 'amount' => $sym . number_format((float) ($c->total ?? 0), 2),
                    'currency' => $c->currency ?? \App\Models\RegionalSetting::getDefaultCurrency(),
                    'status' => ucfirst($c->status ?? 'draft'),
                    'customernotes', 'notes' => $c->customer_notes ?? '',
                    'terms', 'termsandconditions' => $c->terms_and_conditions ?? '',
                    default => $c->{$normKey} ?? ($c->getAttribute($normKey) ?? '-')
                };
            }
            $rows[] = $row;
        }

        return [$headings, $rows];
    }

    private function getCurrencySymbol(?string $currencyCode): string
    {
        return \App\Models\RegionalSetting::getCurrencySymbol($currencyCode);
    }

    private function authenticateFromToken(Request $request): void
    {
        if (!$request->bearerToken() && $request->has('token')) {
            try {
                $user = auth('api')->setToken($request->token)->user();
                if ($user) {
                    auth('api')->setUser($user);
                }
            } catch (\Throwable $e) {}
        }

        if (!auth('api')->check()) {
            abort(403, 'Forbidden - Access denied. Please provide a valid token.');
        }
    }
}
