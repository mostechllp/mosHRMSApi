<?php

namespace App\Modules\Subscriptions\Services;

use App\Modules\Subscriptions\Mail\SubscriptionMail;
use App\Modules\Subscriptions\Models\Client;
use App\Modules\Subscriptions\Models\Payment;
use App\Modules\Subscriptions\Models\Plan;
use App\Modules\Subscriptions\Models\Setting;
use App\Modules\Subscriptions\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * All changes to periods and payments. Each one locks the client row first, so two
 * people working on the same client cannot create overlapping periods or review twice.
 */
class SubscriptionService
{
    /** 31 Dec + monthly = 30 Jan. */
    public static function endDate(string $start, string $cycle): string
    {
        $start = CarbonImmutable::parse($start);
        $next = $cycle === 'yearly' ? $start->addYearNoOverflow() : $start->addMonthNoOverflow();

        return $next->subDay()->toDateString();
    }

    /** Create a period, or save/finalise an existing draft. */
    public function assign(array $data, int $userId, ?Subscription $draft = null): Subscription
    {
        $subscription = DB::transaction(function () use ($data, $userId, $draft) {
            $client = $this->lock($data['client_id']);
            if ($draft) {
                $draft = $draft->fresh() ?? $this->fail('subscription', 'This draft no longer exists.');
                if ($draft->status !== 'draft') {
                    $this->fail('subscription', 'Only drafts can be edited.');
                }
            }

            $plan = Plan::findOrFail($data['plan_id']);
            if ($plan->status !== 'active') {
                $this->fail('plan_id', 'This plan is inactive.');
            }
            if (isset($data['billing_cycle']) && $data['billing_cycle'] !== $plan->billing_cycle) {
                $this->fail('billing_cycle', "This plan is billed {$plan->billing_cycle}.");
            }

            $discount = round((float) ($data['discount'] ?? 0), 2);
            if ($discount > $plan->price) {
                $this->fail('discount', 'The discount cannot be more than the plan price.');
            }

            $isDraft = (bool) ($data['save_as_draft'] ?? false);
            $paid = $data['payment_status'] === 'approved';
            $end = self::endDate($data['start_date'], $plan->billing_cycle);
            if (!$isDraft) {
                $this->assertPeriodFree($client, $data['start_date'], $end, $draft?->id);
            }

            $subscription = $draft ?? new Subscription(['created_by' => $userId]);
            $subscription->fill($this->planSnapshot($plan) + [
                'client_id' => $client->id,
                'discount' => $discount,
                'final_amount' => round($plan->price - $discount, 2),
                'start_date' => $data['start_date'],
                'end_date' => $end,
                'grace_days' => $data['grace_days'] ?? Setting::current()->grace_days,
                'status' => $isDraft ? 'draft' : ($paid ? 'active' : 'pending'),
                'notes' => $data['notes'] ?? null,
                'notify_client' => (bool) ($data['notify_client'] ?? false),
                'updated_by' => $userId,
            ])->save();

            $payment = $subscription->payments()->first() ?? new Payment();
            $this->fillPayment($payment, $subscription, $data);
            $payment->status = $isDraft ? 'draft' : 'pending';
            $payment->submitted_at = $isDraft ? null : now();
            if (!$isDraft && $paid) {
                $payment->fill([
                    'status' => 'approved',
                    'reviewed_by' => $userId,
                    'reviewed_at' => now(),
                    'remarks' => 'Marked as paid when assigned',
                ]);
            }
            $payment->save();

            return $subscription;
        });

        return $subscription->load('client', 'latestPayment');
    }

    public function deleteDraft(Subscription $subscription): void
    {
        DB::transaction(function () use ($subscription) {
            $this->lock($subscription->client_id);
            if ($subscription->refresh()->status !== 'draft') {
                $this->fail('subscription', 'Only drafts can be deleted.');
            }
            $subscription->delete();
        });
    }

    /** Add details to the pending payment, or submit a new one after a rejection. */
    public function submitPayment(Subscription $subscription, array $data): Payment
    {
        return DB::transaction(function () use ($subscription, $data) {
            $client = $this->lock($subscription->client_id);
            $subscription->refresh();

            if (!in_array($subscription->status, ['pending', 'rejected'], true)) {
                $this->fail('subscription', 'This subscription is not waiting for a payment.');
            }
            if ($subscription->status === 'rejected') {
                $this->assertPeriodFree(
                    $client,
                    $subscription->start_date->toDateString(),
                    $subscription->end_date->toDateString(),
                    $subscription->id,
                );
                $subscription->update(['status' => 'pending']);
            }

            $payment = $subscription->payments()->where('status', 'pending')->first() ?? new Payment();
            $this->fillPayment($payment, $subscription, $data);
            $payment->fill(['status' => 'pending', 'submitted_at' => now()])->save();

            return $payment;
        });
    }

    public function review(Payment $payment, bool $approve, ?string $remarks, int $userId): Payment
    {
        return DB::transaction(function () use ($payment, $approve, $remarks, $userId) {
            $this->lock($payment->client_id);
            if ($payment->refresh()->status !== 'pending') {
                $this->fail('payment', "This payment is already {$payment->status}.");
            }

            $payment->update([
                'status' => $approve ? 'approved' : 'rejected',
                'remarks' => $remarks ?? ($approve ? 'Verified' : null),
                'reviewed_by' => $userId,
                'reviewed_at' => now(),
            ]);
            $payment->subscription->update([
                'status' => $approve ? 'active' : 'rejected',
                'updated_by' => $userId,
            ]);

            return $payment;
        });
    }

    /**
     * "Save validity": corrects the current period, or adds the next one when the
     * new start date is after the current period ends.
     */
    public function updateValidity(Client $client, array $data, int $userId): void
    {
        DB::transaction(function () use ($client, $data, $userId) {
            $client = $this->lock($client->id);
            $current = ClientStatus::for($client)->current;
            $start = CarbonImmutable::parse($data['start_date'], 'UTC');
            $isNext = !$current || $start->gt($current->end_date);

            if (!$isNext && $start->gt(ClientStatus::today()) && $current->start_date->lte(ClientStatus::today())) {
                $this->fail('start_date', 'This would interrupt current access. Start today or earlier, or after '
                    . $current->end_date->toDateString() . '.');
            }

            $this->assertPeriodFree($client, $data['start_date'], $data['end_date'], $isNext ? null : $current->id);

            $period = $isNext ? new Subscription([
                'client_id' => $client->id,
                'status' => 'active',
                'grace_days' => $current?->grace_days ?? Setting::current()->grace_days,
                'created_by' => $userId,
            ]) : $current;

            if ($isNext || (int) $data['plan_id'] !== $period->plan_id) {
                $plan = Plan::findOrFail($data['plan_id']);
                if ($plan->status !== 'active' && $plan->id !== $current?->plan_id) {
                    $this->fail('plan_id', 'This plan is inactive.');
                }
                $period->fill($this->planSnapshot($plan) + ['discount' => 0, 'final_amount' => $plan->price]);
            }

            $period->fill([
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
                'updated_by' => $userId,
            ])->save();
        });
    }

    /** Email problems are logged, never allowed to undo a saved change. */
    public function notify(Client $client, string $subject, array $lines): bool
    {
        if (!$client->email) {
            return false;
        }

        try {
            Mail::to($client->email)->send(new SubscriptionMail($subject, $client->name, $lines));

            return true;
        } catch (\Throwable $e) {
            Log::error('Subscription email failed', ['client_id' => $client->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    private function lock(int $clientId): Client
    {
        return Client::query()->lockForUpdate()->findOrFail($clientId);
    }

    private function planSnapshot(Plan $plan): array
    {
        return [
            'plan_id' => $plan->id,
            'plan_name' => $plan->display_name,
            'billing_cycle' => $plan->billing_cycle,
            'employee_limit' => $plan->employee_limit,
            'plan_price' => $plan->price,
        ];
    }

    private function fillPayment(Payment $payment, Subscription $subscription, array $data): void
    {
        $reference = $data['transaction_reference'] ?? $payment->reference;
        if ($reference !== null) {
            $used = Payment::where('reference', $reference)
                ->whereIn('status', ['pending', 'approved'])
                ->when($payment->exists, fn ($q) => $q->whereKeyNot($payment->id))
                ->exists();
            if ($used) {
                $this->fail('transaction_reference', 'This transaction reference is already used by another payment.');
            }
        }

        $payment->fill([
            'subscription_id' => $subscription->id,
            'client_id' => $subscription->client_id,
            'plan_name' => $subscription->plan_name,
            'period_start' => $subscription->start_date,
            'period_end' => $subscription->end_date,
            'amount' => $subscription->final_amount,
            'method' => $data['payment_method'] ?? $payment->method,
            'reference' => $reference,
        ]);
        if (isset($data['screenshot'])) {
            $payment->screenshot_path = $data['screenshot']->store('subscriptions/payments', 'private');
        }
    }

    private function assertPeriodFree(Client $client, string $start, string $end, ?int $ignoreId): void
    {
        $clash = $client->subscriptions()
            ->whereIn('status', ['active', 'pending'])
            ->whereDate('start_date', '<=', $end)
            ->whereDate('end_date', '>=', $start)
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->orderBy('start_date')
            ->first();

        if ($clash) {
            $this->fail('start_date', sprintf(
                'These dates overlap the %s %s subscription (%s to %s).',
                $clash->status,
                $clash->plan_name,
                $clash->start_date->toDateString(),
                $clash->end_date->toDateString(),
            ));
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
