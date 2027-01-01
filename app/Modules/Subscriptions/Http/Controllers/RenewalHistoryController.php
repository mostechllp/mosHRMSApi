<?php

namespace App\Modules\Subscriptions\Http\Controllers;

use App\Http\Controllers\Api\ApiController;
use App\Modules\Subscriptions\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Reviewed payments, newest decision first. */
class RenewalHistoryController extends ApiController
{
    use ExportsCsv;

    public function index(Request $request): JsonResponse
    {
        $request->validate(['per_page' => 'nullable|integer|min:1|max:100']);

        return $this->success(
            $this->query($request)
                ->paginate($request->integer('per_page', 20))
                ->through(fn (Payment $p) => $this->row($p))
        );
    }

    public function export(Request $request): StreamedResponse
    {
        return $this->csv(
            'renewal-history.csv',
            ['Date', 'Client', 'Plan', 'Amount', 'Reference', 'Valid from', 'Valid to', 'Decision', 'Reviewed by', 'Remarks'],
            $this->query($request)->get()->map(function (Payment $p) {
                $row = $this->row($p);
                unset($row['payment_id'], $row['client_id']);

                return array_values($row);
            }),
        );
    }

    private function row(Payment $p): array
    {
        $approved = $p->status === 'approved';

        return [
            'payment_id' => $p->id,
            'client_id' => $p->client_id,
            'date' => $this->localDate($p->reviewed_at),
            'client' => $p->client->name,
            'plan' => $p->plan_name,
            'amount' => $p->amount,
            'reference' => $p->reference,
            'valid_from' => $approved ? $p->period_start->toDateString() : null,
            'valid_to' => $approved ? $p->period_end->toDateString() : null,
            'decision' => $p->status,
            'reviewed_by' => $p->reviewer?->username,
            'remarks' => $p->remarks,
        ];
    }

    private function query(Request $request): Builder
    {
        $filters = $request->validate([
            'search' => 'nullable|string|max:255',
            'decision' => 'nullable|in:approved,rejected',
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d|after_or_equal:date_from',
        ]);
        $day = fn (string $date) => CarbonImmutable::parse($date, config('subscriptions.timezone'));

        return Payment::with('client:id,name', 'reviewer:id,username')
            ->whereIn('status', isset($filters['decision']) ? [$filters['decision']] : ['approved', 'rejected'])
            ->when($filters['date_from'] ?? null, fn ($q, $v) => $q->where('reviewed_at', '>=', $day($v)->utc()))
            ->when($filters['date_to'] ?? null, fn ($q, $v) => $q->where('reviewed_at', '<', $day($v)->addDay()->utc()))
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q
                ->where('reference', 'like', "%{$s}%")
                ->orWhereHas('client', fn ($q) => $q->where('name', 'like', "%{$s}%"))))
            ->latest('reviewed_at')->latest('id');
    }
}
