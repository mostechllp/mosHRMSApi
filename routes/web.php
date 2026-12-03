<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Artisan;
use App\Http\Controllers\Api\Admin\Accounts\PurchaseOrderApiController;

Route::get('/', function () {
    return view('welcome');
});

// Public Purchase Order Share Link View
Route::get('/purchase-orders/share/{token}', [PurchaseOrderApiController::class, 'viewPublic']);
Route::get('/purchase-orders/share/{token}/pdf', [PurchaseOrderApiController::class, 'downloadPublicPdf']);

Route::get('/run-migrations', function () {
    Artisan::call('migrate:fresh', ['--force' => true]);
    return 'Migration runned successfully';
});

Route::get('/run-new-migrations', function () {
    Artisan::call('migrate', ['--force' => true]);
    return 'Migration runned successfully';
});


Route::get('/run-seeder', function () {
    Artisan::call('db:seed', ['--force' => true]);
    return 'Database seeded successfully';
});

Route::get('/optimize-clear', function () {
    Artisan::call('optimize:clear');
    return 'Optimization cache cleared';
});

Route::get('/storage-link', function () {
    Artisan::call('storage:link');
    return 'Storage linked';
});
