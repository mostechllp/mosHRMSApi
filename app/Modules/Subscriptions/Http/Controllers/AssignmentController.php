<?php

namespace App\Modules\Subscriptions\Http\Controllers;

use App\Http\Controllers\Api\ApiController;
use App\Modules\Subscriptions\Models\Client;
use App\Modules\Subscriptions\Models\Payment;
use App\Modules\Subscriptions\Models\Plan;
use App\Modules\Subscriptions\Models\Setting;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AssignmentController extends ApiController
{
    public function __construct(private SubscriptionService $service)
    {
    }

    public function formOptions(): JsonResponse
    {
        return $this->success([
            'clients' => Client::orderBy('name')->get(['id', 'name', 'email']),
            'plans' => Plan::where('status', 'active')->orderBy('price')->get(),
            'billing_cycles' => Plan::CYCLES,
            'payment_methods' => Payment::METHODS,
            'payment_statuses' => ['pending', 'approved'],
            'default_grace_days' => Setting::current()->grace_days,
            'currency' => config('subscriptions.currency'),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => 'nullable|in:draft,pending,active,rejected',
            'client_id' => 'nullable|integer',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        return $this->success(
            Subscription::with('client:id,name', 'latestPayment')
                ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
                ->when($filters['client_id'] ?? null, fn ($q, $v) => $q->where('client_id', $v))
                ->latest('id')
                ->paginate($filters['per_page'] ?? 20)
        );
    }

    public function show(Subscription $subscription): JsonResponse
    {
        return $this->success($subscription->load('client', 'latestPayment'));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->save($request, null);
    }

    public function update(Request $request, Subscription $subscription): JsonResponse
    {
        return $this->save($request, $subscription);
    }

    public function destroy(Subscription $subscription): JsonResponse
    {
        $this->service->deleteDraft($subscription);

        return $this->success(null, 'Draft deleted successfully');
    }

    public function submitPayment(Request $request, Subscription $subscription): JsonResponse
    {
        $payment = $this->service->submitPayment($subscription, $request->validate($this->paymentRules()));

        return $this->success($payment, 'Payment submitted for verification');
    }

    private function save(Request $request, ?Subscription $draft): JsonResponse
    {
        $data = $request->validate([
            'client_id' => 'required|integer|exists:subscription_clients,id',
            'plan_id' => 'required|integer|exists:subscription_plans,id',
            'billing_cycle' => ['nullable', Rule::in(Plan::CYCLES)],
            'start_date' => 'required|date_format:Y-m-d',
            'grace_days' => 'nullable|integer|min:0|max:365',
            'discount' => 'nullable|numeric|decimal:0,2|min:0',
            'payment_status' => 'required|in:pending,approved',
            'notes' => 'nullable|string|max:5000',
            'notify_client' => 'nullable|boolean',
            'save_as_draft' => 'nullable|boolean',
        ] + $this->paymentRules());

        $subscription = $this->service->assign($data, $request->user('api')->id, $draft);
        $isDraft = $subscription->status === 'draft';

        $notified = !$isDraft && $subscription->notify_client && $this->service->notify(
            $subscription->client,
            'Your subscription plan',
            [
                "Plan: {$subscription->plan_name} (up to {$subscription->employee_limit} employees)",
                "Validity: {$subscription->start_date->format('d M Y')} to {$subscription->end_date->format('d M Y')}",
                'Amount: ' . config('subscriptions.currency') . ' ' . number_format($subscription->final_amount, 2),
                $subscription->status === 'active'
                    ? 'Payment received. Thank you.'
                    : 'The plan will be activated once your payment is verified.',
            ],
        );

        return $this->success(
            $subscription->toArray() + ['client_notified' => $notified],
            $isDraft ? 'Draft saved successfully' : 'Plan assigned successfully',
            $draft ? 200 : 201,
        );
    }

    private function paymentRules(): array
    {
        return [
            'payment_method' => ['nullable', Rule::in(Payment::METHODS)],
            'transaction_reference' => 'nullable|string|max:100',
            'screenshot' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|max:5120',
        ];
    }
}
