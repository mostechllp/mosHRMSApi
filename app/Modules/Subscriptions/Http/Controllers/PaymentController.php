<?php

namespace App\Modules\Subscriptions\Http\Controllers;

use App\Http\Controllers\Api\ApiController;
use App\Modules\Subscriptions\Models\Payment;
use App\Modules\Subscriptions\Services\SubscriptionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PaymentController extends ApiController
{
    use ExportsCsv;

    public function __construct(private SubscriptionService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate(['per_page' => 'nullable|integer|min:1|max:100']);
        $monthStart = now(config('subscriptions.timezone'))->startOfMonth()->utc();

        return $this->success([
            'summary' => [
                'pending' => Payment::where('status', 'pending')->count(),
                'approved_this_month' => Payment::where('status', 'approved')->where('reviewed_at', '>=', $monthStart)->count(),
                'rejected' => Payment::where('status', 'rejected')->count(),
            ],
            'payments' => $this->query($request)->paginate($request->integer('per_page', 20)),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $rows = $this->query($request)->get()->map(fn (Payment $p) => [
            $p->client->name, $p->plan_name, $p->amount, $p->method, $p->reference,
            $this->localDate($p->submitted_at), $p->status, $p->remarks,
        ]);

        return $this->csv(
            'subscription-payments.csv',
            ['Client', 'Plan', 'Amount', 'Method', 'Reference', 'Submitted', 'Status', 'Remarks'],
            $rows,
        );
    }

    public function show(Payment $payment): JsonResponse
    {
        return $this->success($payment->load('client:id,name', 'reviewer:id,username', 'subscription'));
    }

    public function screenshot(Payment $payment): StreamedResponse
    {
        abort_unless($payment->screenshot_path && Storage::disk('private')->exists($payment->screenshot_path), 404);

        return Storage::disk('private')->response($payment->screenshot_path);
    }

    public function approve(Request $request, Payment $payment): JsonResponse
    {
        $data = $request->validate(['remarks' => 'nullable|string|max:500']);

        return $this->review($request, $payment, true, $data['remarks'] ?? null);
    }

    public function reject(Request $request, Payment $payment): JsonResponse
    {
        $data = $request->validate(['remarks' => 'required|string|max:500']);

        return $this->review($request, $payment, false, $data['remarks']);
    }

    private function review(Request $request, Payment $payment, bool $approve, ?string $remarks): JsonResponse
    {
        $payment = $this->service->review($payment, $approve, $remarks, $request->user('api')->id);

        return $this->success(
            $payment->load('client:id,name', 'reviewer:id,username', 'subscription'),
            $approve ? 'Payment approved and subscription activated' : 'Payment rejected',
        );
    }

    private function query(Request $request): Builder
    {
        $filters = $request->validate([
            'status' => 'nullable|in:pending,approved,rejected',
            'search' => 'nullable|string|max:255',
        ]);

        return Payment::with('client:id,name', 'reviewer:id,username')
            ->where('status', '!=', 'draft')
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q
                ->where('reference', 'like', "%{$s}%")
                ->orWhereHas('client', fn ($q) => $q->where('name', 'like', "%{$s}%"))))
            ->latest('submitted_at')->latest('id');
    }
}
