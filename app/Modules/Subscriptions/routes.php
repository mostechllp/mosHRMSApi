<?php

use App\Modules\Subscriptions\Http\Controllers\AssignmentController;
use App\Modules\Subscriptions\Http\Controllers\ClientController;
use App\Modules\Subscriptions\Http\Controllers\DashboardController;
use App\Modules\Subscriptions\Http\Controllers\PaymentController;
use App\Modules\Subscriptions\Http\Controllers\PlanController;
use App\Modules\Subscriptions\Http\Controllers\RenewalHistoryController;
use App\Modules\Subscriptions\Http\Controllers\SettingController;
use Illuminate\Support\Facades\Route;

// Prefix: /api/admin/subscriptions

Route::get('dashboard', DashboardController::class);

// Client Subscriptions
Route::get('clients', [ClientController::class, 'index']);
Route::post('clients', [ClientController::class, 'store']);
Route::get('clients/{client}', [ClientController::class, 'show'])->whereNumber('client');
Route::put('clients/{client}', [ClientController::class, 'update'])->whereNumber('client');
Route::put('clients/{client}/validity', [ClientController::class, 'updateValidity'])->whereNumber('client');
Route::post('clients/{client}/suspend', [ClientController::class, 'suspend'])->whereNumber('client');
Route::post('clients/{client}/resume', [ClientController::class, 'resume'])->whereNumber('client');

// Subscription Plans
Route::get('plans', [PlanController::class, 'index']);
Route::post('plans', [PlanController::class, 'store']);
Route::get('plans/{plan}', [PlanController::class, 'show'])->whereNumber('plan');
Route::put('plans/{plan}', [PlanController::class, 'update'])->whereNumber('plan');

// Assign Plan
Route::get('assignments/form-options', [AssignmentController::class, 'formOptions']);
Route::get('assignments', [AssignmentController::class, 'index']);
Route::post('assignments', [AssignmentController::class, 'store']);
Route::get('assignments/{subscription}', [AssignmentController::class, 'show'])->whereNumber('subscription');
Route::put('assignments/{subscription}', [AssignmentController::class, 'update'])->whereNumber('subscription');
Route::delete('assignments/{subscription}', [AssignmentController::class, 'destroy'])->whereNumber('subscription');
Route::post('assignments/{subscription}/payment', [AssignmentController::class, 'submitPayment'])->whereNumber('subscription');

// Payment Verification
Route::get('payments', [PaymentController::class, 'index']);
Route::get('payments/export', [PaymentController::class, 'export']);
Route::get('payments/{payment}', [PaymentController::class, 'show'])->whereNumber('payment');
Route::get('payments/{payment}/screenshot', [PaymentController::class, 'screenshot'])->whereNumber('payment');
Route::post('payments/{payment}/approve', [PaymentController::class, 'approve'])->whereNumber('payment');
Route::post('payments/{payment}/reject', [PaymentController::class, 'reject'])->whereNumber('payment');

// Renewal History
Route::get('renewals', [RenewalHistoryController::class, 'index']);
Route::get('renewals/export', [RenewalHistoryController::class, 'export']);

// Subscription Settings
Route::get('settings', [SettingController::class, 'show']);
Route::put('settings', [SettingController::class, 'update']);
Route::get('settings/qr-code', [SettingController::class, 'qrCode']);
