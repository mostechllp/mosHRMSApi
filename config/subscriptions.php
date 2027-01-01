<?php

return [
    // Turn on only in the central (vendor) install. When off, the module registers
    // no routes, migrations or commands, so client installs never expose it.
    'enabled' => (bool) env('SUBSCRIPTIONS_ENABLED', false),

    // Role names allowed to manage subscriptions, comma separated.
    'roles' => array_values(array_filter(array_map('trim', explode(',', (string) env('SUBSCRIPTIONS_ROLES', 'Super Admin'))))),

    // Decides what "today" and "this month" mean for validity and reminders.
    'timezone' => env('SUBSCRIPTIONS_TIMEZONE', 'Asia/Kolkata'),

    'currency' => 'INR',

    // A client is "expiring" when this many days or fewer remain.
    'expiring_days' => 30,
];
