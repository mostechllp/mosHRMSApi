<?php

namespace App\Modules\Subscriptions\Http\Controllers;

use App\Http\Controllers\Api\ApiController;
use App\Modules\Subscriptions\Models\Client;
use App\Modules\Subscriptions\Services\ClientStatus;
use App\Modules\Subscriptions\Services\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;

class ClientController extends ApiController
{
    public function __construct(private SubscriptionService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => 'nullable|string|max:255',
            'status' => ['nullable', Rule::in(['all', ...ClientStatus::ALL])],
            'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
        ]);
        $status = $filters['status'] ?? 'all';

        // Status depends on dates and chained renewals, so it is filtered after loading.
        $rows = Client::with('subscriptions')
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where('name', 'like', "%{$s}%"))
            ->orderBy('name')
            ->get()
            ->map(fn (Client $c) => $this->row($c))
            ->when($status !== 'all', fn ($rows) => $rows->where('status', $status))
            ->values();

        $perPage = (int) ($filters['per_page'] ?? 20);
        $page = (int) ($filters['page'] ?? 1);

        return $this->success(new LengthAwarePaginator(
            $rows->forPage($page, $perPage)->values(),
            $rows->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        ));
    }

    public function store(Request $request): JsonResponse
    {
        $client = Client::create($request->validate($this->rules()));

        return $this->success($this->row($client), 'Client created successfully', 201);
    }

    public function show(Client $client): JsonResponse
    {
        return $this->success($this->row($client) + [
            'periods' => $client->subscriptions()->with('latestPayment')->orderByDesc('start_date')->get(),
        ]);
    }

    public function update(Request $request, Client $client): JsonResponse
    {
        $client->update($request->validate($this->rules($client)));

        return $this->success($this->row($client), 'Client updated successfully');
    }

    public function updateValidity(Request $request, Client $client): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => 'required|integer|exists:subscription_plans,id',
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date',
        ]);
        $this->service->updateValidity($client, $data, $request->user('api')->id);

        return $this->success($this->row($client->fresh()), 'Validity saved successfully');
    }

    public function suspend(Client $client): JsonResponse
    {
        $client->update(['suspended_at' => $client->suspended_at ?? now()]);

        return $this->success($this->row($client), 'Access suspended');
    }

    public function resume(Client $client): JsonResponse
    {
        $client->update(['suspended_at' => null]);

        return $this->success($this->row($client), 'Access resumed');
    }

    private function row(Client $client): array
    {
        return [
            'client_id' => $client->id,
            'client' => $client->name,
            'contact_person' => $client->contact_person,
            'email' => $client->email,
            'phone' => $client->phone,
            'domain' => $client->domain,
        ] + ClientStatus::for($client)->toArray();
    }

    private function rules(?Client $client = null): array
    {
        return [
            'name' => ['required', 'string', 'max:255', Rule::unique('subscription_clients')->ignore($client)],
            'contact_person' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:30',
            'domain' => [
                'nullable', 'string', 'max:255', 'regex:/^[a-z0-9.-]+\.[a-z]{2,}$/i',
                Rule::unique('subscription_clients')->ignore($client),
            ],
        ];
    }
}
