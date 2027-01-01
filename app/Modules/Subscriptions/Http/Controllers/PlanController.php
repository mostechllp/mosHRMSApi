<?php

namespace App\Modules\Subscriptions\Http\Controllers;

use App\Http\Controllers\Api\ApiController;
use App\Modules\Subscriptions\Models\Plan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PlanController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'billing_cycle' => ['nullable', Rule::in(Plan::CYCLES)],
            'status' => 'nullable|in:active,inactive',
        ]);

        return $this->success(Plan::where(array_filter($filters))->orderBy('price')->get());
    }

    public function store(Request $request): JsonResponse
    {
        return $this->success(Plan::create($this->validated($request)), 'Plan created successfully', 201);
    }

    public function show(Plan $plan): JsonResponse
    {
        return $this->success($plan);
    }

    /** Existing subscriptions keep the price and limit they were sold with. */
    public function update(Request $request, Plan $plan): JsonResponse
    {
        $plan->update($this->validated($request, $plan));

        return $this->success($plan, 'Plan updated successfully');
    }

    private function validated(Request $request, ?Plan $plan = null): array
    {
        return $request->validate([
            'name' => [
                'required', 'string', 'max:100',
                Rule::unique('subscription_plans')
                    ->where('billing_cycle', $request->input('billing_cycle'))
                    ->ignore($plan),
            ],
            'billing_cycle' => ['required', Rule::in(Plan::CYCLES)],
            'price' => 'required|numeric|decimal:0,2|min:0|max:9999999999',
            'employee_limit' => 'required|integer|min:1|max:1000000',
            'status' => 'sometimes|required|in:active,inactive',
        ]);
    }
}
