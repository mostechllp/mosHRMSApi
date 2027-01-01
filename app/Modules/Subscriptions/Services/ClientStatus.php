<?php

namespace App\Modules\Subscriptions\Services;

use App\Modules\Subscriptions\Models\Client;
use App\Modules\Subscriptions\Models\Subscription;
use Carbon\CarbonImmutable;

/**
 * Works out a client's current plan, validity and status from its periods.
 * Nothing here is stored, so a status can never be out of date.
 */
class ClientStatus
{
    public const ALL = ['active', 'expiring', 'grace', 'expired', 'scheduled', 'pending', 'suspended', 'none'];

    /** Statuses in which the client can use the product normally. */
    public const WITH_ACCESS = ['active', 'expiring', 'grace'];

    private function __construct(
        public readonly string $status,
        public readonly ?Subscription $current,
        public readonly ?CarbonImmutable $validUntil,
        public readonly ?int $daysLeft,
    ) {
    }

    public static function today(): CarbonImmutable
    {
        // Date columns are read as UTC midnight, so "today" is too.
        return CarbonImmutable::parse(now(config('subscriptions.timezone'))->toDateString(), 'UTC');
    }

    public static function for(Client $client): self
    {
        $today = self::today();
        $periods = $client->subscriptions->where('status', 'active')->sortBy('start_date')->values();
        $current = $periods->last(fn (Subscription $s) => $s->start_date->lte($today));

        if (!$current) {
            $next = $periods->first();
            $status = $next ? 'scheduled' : ($client->subscriptions->contains('status', 'pending') ? 'pending' : 'none');

            return new self(
                $client->suspended_at ? 'suspended' : $status,
                $next,
                $next ? CarbonImmutable::instance($next->end_date) : null,
                null,
            );
        }

        // An approved renewal that starts right after the current period extends it.
        $last = $current;
        foreach ($periods as $period) {
            if ($period->start_date->gt($last->end_date) && $period->start_date->lte($last->end_date->copy()->addDay())) {
                $last = $period;
            }
        }

        $end = CarbonImmutable::instance($last->end_date);
        $days = (int) $today->diffInDays($end, false);

        $status = match (true) {
            $client->suspended_at !== null => 'suspended',
            $days > config('subscriptions.expiring_days') => 'active',
            $days >= 0 => 'expiring',
            -$days <= $last->grace_days => 'grace',
            default => 'expired',
        };

        return new self($status, $current, $end, max(0, $days));
    }

    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'plan_id' => $this->current?->plan_id,
            'plan' => $this->current?->plan_name,
            'employee_limit' => $this->current?->employee_limit,
            'start_date' => $this->current?->start_date->toDateString(),
            'end_date' => $this->current?->end_date->toDateString(),
            'valid_until' => $this->validUntil?->toDateString(),
            'days_left' => $this->daysLeft,
        ];
    }
}
