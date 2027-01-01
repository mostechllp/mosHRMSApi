<?php

namespace App\Modules\Subscriptions\Console;

use App\Modules\Subscriptions\Models\Client;
use App\Modules\Subscriptions\Models\Setting;
use App\Modules\Subscriptions\Services\ClientStatus;
use App\Modules\Subscriptions\Services\SubscriptionService;
use Illuminate\Console\Command;

class SendExpiryReminders extends Command
{
    protected $signature = 'subscriptions:send-reminders';

    protected $description = 'Email clients whose subscription expires in one of the configured reminder days';

    public function handle(SubscriptionService $service): int
    {
        $days = Setting::current()->reminder_days;
        $today = ClientStatus::today()->toDateString();
        $sent = 0;

        foreach (Client::with('subscriptions')->whereNotNull('email')->get() as $client) {
            $state = ClientStatus::for($client);
            if (
                !in_array($state->status, ['active', 'expiring'], true)
                || !in_array($state->daysLeft, $days, true)
                || $client->last_reminded_on?->toDateString() === $today
            ) {
                continue;
            }

            $ok = $service->notify($client, 'Your subscription is expiring soon', [
                "Your {$state->current->plan_name} subscription is valid until {$state->validUntil->format('d M Y')}.",
                'Please renew before this date to avoid interruption.',
            ]);
            if ($ok) {
                $client->update(['last_reminded_on' => $today]);
                $sent++;
            }
        }

        $this->info("Reminders sent: {$sent}");

        return self::SUCCESS;
    }
}
