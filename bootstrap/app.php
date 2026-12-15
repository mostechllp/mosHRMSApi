<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Http\Middleware\PermissionMiddleware;
use App\Http\Middleware\EnsureEmployeeAuthenticated;
use App\Http\Middleware\TrackAccountsReportVisit;
use Carbon\CarbonInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'employee.auth' => EnsureEmployeeAuthenticated::class,
            'permission' => PermissionMiddleware::class,
            'accounts.track_visit' => TrackAccountsReportVisit::class,
        ]);
        $middleware->appendToGroup('api', TrackAccountsReportVisit::class);
    })
    ->withSchedule(function (\Illuminate\Console\Scheduling\Schedule $schedule) {
        // $schedule->command('documents:check-expiry')->weeklyOn(CarbonInterface::MONDAY, '00:05');
        // $schedule->command('hr:check-probation-contract')->weeklyOn(CarbonInterface::MONDAY, '00:05');
        // $schedule->command('hr:check-special-days')->weeklyOn(CarbonInterface::MONDAY, '00:05');
        // $schedule->command('projects:notify-domain-expiries')->weeklyOn(CarbonInterface::MONDAY, '00:05');
        // $schedule->command('leave:accrue')->weeklyOn(CarbonInterface::MONDAY, '00:05');
    
        $schedule->command('documents:check-expiry')->weeklyOn(CarbonInterface::MONDAY, '00:05');
        $schedule->command('hr:check-probation-contract')->weeklyOn(CarbonInterface::MONDAY, '00:05');
        $schedule->command('hr:check-special-days')->weeklyOn(CarbonInterface::MONDAY, '00:05');
        $schedule->command('projects:notify-domain-expiries')->weeklyOn(CarbonInterface::MONDAY, '00:05');
        // Employee Leave Accrual: End of each month at 23:55
        $schedule->command('leave:accrue')
            ->dailyAt('23:55')
            ->timezone('Asia/Kolkata')
            ->when(function () {
                return now('Asia/Kolkata')->isLastOfMonth();
            });

        // Catch-up run on the 1st of every month at 00:05 to ensure any uncredited month is processed
        $schedule->command('leave:accrue')
            ->monthlyOn(1, '00:05')
            ->timezone('Asia/Kolkata');


        // Auto-generate payroll for all active employees for the previous month
        // Runs at 00:05 on the 1st of every month
        $schedule->command('payroll:generate-monthly')->monthlyOn(30, '23:59');

        // Remind employees who haven't punched in once 1 hour has passed
        // since their scheduled working-hour start time.
        // $schedule->command('attendance:send-punchin-reminders')->dailyAt('09:00');

        $schedule->command('accounts:run-scheduled-reports')
            ->everyMinute()
            ->withoutOverlapping(10);

        // End-of-day overtime summary email to HR at 11:59 PM (Asia/Dubai)
        $schedule->command('attendance:send-daily-overtime-summary')
            ->dailyAt('23:59')
            ->timezone('Asia/Dubai');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (\Illuminate\Validation\ValidationException $e, $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Validation Error',
                    'errors' => $e->errors()
                ], 422);
            }
        });

        $exceptions->render(function (\Illuminate\Auth\AuthenticationException $e, $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthenticated',
                ], 401);
            }
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e, $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Resource not found',
                ], 404);
            }
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException $e, $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Forbidden - Access denied',
                ], 403);
            }
        });
    })->create();
