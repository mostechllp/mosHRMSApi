<?php

namespace App\Services\Accounts\ReportsHub;

use Carbon\Carbon;

class ScheduleNextRunService
{
    /**
     * Compute the next UTC execution timestamp for a schedule.
     */
    public function computeNextRunUtc(
        string $frequency,
        array $config,
        string $timezone,
        Carbon $startsAt,
        ?Carbon $endsAt = null,
        ?Carbon $after = null
    ): ?Carbon {
        $tz = $this->normalizeTimezone($timezone);
        $cursor = $startsAt->copy()->setTimezone($tz);
        $threshold = ($after ?? Carbon::now('UTC'))->copy()->setTimezone($tz);

        $sendTime = (string) ($config['send_time'] ?? $cursor->format('H:i'));
        [$hour, $minute] = $this->parseTime($sendTime);
        $interval = max(1, (int) ($config['interval'] ?? 1));

        if ($frequency !== 'hourly') {
            $cursor->setTime($hour, $minute, 0);
        }

        $iterations = 0;
        while ($cursor->lessThanOrEqualTo($threshold) && $iterations < 5000) {
            $cursor = $this->advance($cursor, $frequency, $interval, $config, $hour, $minute);
            $iterations++;
        }

        $utcNext = $cursor->copy()->setTimezone('UTC');
        if ($endsAt !== null && $utcNext->greaterThan($endsAt->copy()->setTimezone('UTC'))) {
            return null;
        }

        return $utcNext;
    }

    private function advance(
        Carbon $current,
        string $frequency,
        int $interval,
        array $config,
        int $hour,
        int $minute
    ): Carbon {
        return match ($frequency) {
            'hourly' => $current->copy()->addHours($interval),
            'daily'  => $current->copy()->addDays($interval)->setTime($hour, $minute, 0),
            'weekly' => $this->advanceWeekly($current, $interval, $config, $hour, $minute),
            'monthly' => $this->advanceMonthly($current, $interval, $config, $hour, $minute),
            'quarterly' => $this->advanceMonthly($current, $interval * 3, $config, $hour, $minute),
            'yearly' => $this->advanceYearly($current, $interval, $config, $hour, $minute),
            default => $current->copy()->addDay()->setTime($hour, $minute, 0),
        };
    }

    private function advanceWeekly(Carbon $current, int $interval, array $config, int $hour, int $minute): Carbon
    {
        $next = $current->copy()->addWeeks($interval);
        if (isset($config['day_of_week'])) {
            $dow = max(0, min(6, (int) $config['day_of_week']));
            $next->startOfWeek(Carbon::SUNDAY)->addDays($dow);
        }

        return $next->setTime($hour, $minute, 0);
    }

    private function advanceMonthly(Carbon $current, int $months, array $config, int $hour, int $minute): Carbon
    {
        $targetMonth = $current->copy()->startOfMonth()->addMonthsNoOverflow($months);
        $desiredDay = (int) ($config['day_of_month'] ?? $current->day);
        $clampedDay = max(1, min($desiredDay, $targetMonth->daysInMonth));

        return $targetMonth->day($clampedDay)->setTime($hour, $minute, 0);
    }

    private function advanceYearly(Carbon $current, int $years, array $config, int $hour, int $minute): Carbon
    {
        $targetYear = $current->year + $years;
        $month = max(1, min(12, (int) ($config['month_of_year'] ?? $current->month)));
        $anchor = Carbon::create($targetYear, $month, 1, $hour, $minute, 0, $current->timezone);
        $desiredDay = (int) ($config['day_of_month'] ?? $current->day);
        $clampedDay = max(1, min($desiredDay, $anchor->daysInMonth));

        return $anchor->day($clampedDay)->setTime($hour, $minute, 0);
    }

    private function parseTime(string $time): array
    {
        $parts = explode(':', $time);
        $hour = isset($parts[0]) ? max(0, min(23, (int) $parts[0])) : 9;
        $minute = isset($parts[1]) ? max(0, min(59, (int) $parts[1])) : 0;

        return [$hour, $minute];
    }

    private function normalizeTimezone(string $tz): string
    {
        return in_array($tz, timezone_identifiers_list(), true) ? $tz : 'Asia/Kolkata';
    }
}
