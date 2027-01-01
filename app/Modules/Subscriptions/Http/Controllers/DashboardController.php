<?php

namespace App\Modules\Subscriptions\Http\Controllers;

use App\Http\Controllers\Api\ApiController;
use App\Modules\Subscriptions\Models\Client;
use App\Modules\Subscriptions\Models\Payment;
use App\Modules\Subscriptions\Services\ClientStatus;
use Illuminate\Http\JsonResponse;

class DashboardController extends ApiController
{
    public function __invoke(): JsonResponse
    {
        $rows = Client::with('subscriptions')->get()
            ->map(fn (Client $c) => ['client_id' => $c->id, 'client' => $c->name] + ClientStatus::for($c)->toArray());

        return $this->success([
            'summary' => [
                'active_clients' => $rows->whereIn('status', ClientStatus::WITH_ACCESS)->count(),
                'expiring_in_30_days' => $rows->where('status', 'expiring')->count(),
                'expired' => $rows->where('status', 'expired')->count(),
                'pending_payments' => Payment::where('status', 'pending')->count(),
            ],
            'upcoming_expirations' => $rows->whereIn('status', ['expiring', 'grace'])
                ->sortBy('valid_until')->take(10)->values(),
        ]);
    }
}
